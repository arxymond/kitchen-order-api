# Kitchen Order API: Order Queue & Kitchen Throttling

A Laravel 13 / PHP 8.4 backend for a restaurant's mobile ordering platform. The kitchen can only work on **N active orders** at a time. Regular orders are throttled with `429` once it is full, VIP orders always get through, and every order is stored in SQLite.

All four optional bonuses are included: the suggested next pickup time, a VIP priority queue, background auto-completion, and tests. There is also a **concurrency test** showing the capacity limit holds when many requests arrive at the same moment.

---

## Quick start

### Docker (recommended)

```bash
docker compose up --build
```

This starts two containers:

| Service  | What it does                                                         |
|----------|----------------------------------------------------------------------|
| `api`    | HTTP API on **http://localhost:8000** (runs migrations on start)     |
| `worker` | Queue worker that auto-completes orders after `KITCHEN_PREP_SECONDS` |

To watch auto-completion quickly, shorten the prep time:

```bash
KITCHEN_PREP_SECONDS=10 docker compose up --build
```

### Without Docker

Requires PHP 8.3+ with `pdo_sqlite`, and Composer.

```bash
composer setup              # install, create .env, app key, SQLite file, migrate
php artisan serve           # API on http://localhost:8000
php artisan queue:work      # (second terminal) background auto-completion
```

### Running the tests

```bash
composer test               # or: vendor/bin/phpunit
```

---

## Configuration

Set these in `.env` or as environment variables:

| Variable                | Default | Meaning                                                                  |
|-------------------------|---------|--------------------------------------------------------------------------|
| `KITCHEN_CAPACITY`      | `5`     | Maximum number of active orders (**N**)                                  |
| `KITCHEN_PREP_SECONDS`  | `60`    | Time to prepare one order: auto-complete delay and pickup estimate       |
| `KITCHEN_AUTO_COMPLETE` | `true`  | Schedule a background job that completes each order after the prep time |

---

## API

All endpoints accept and return JSON. Timestamps are ISO-8601 in UTC.

### `POST /orders`: create an order

```bash
curl -i -X POST http://localhost:8000/orders \
  -H 'Content-Type: application/json' \
  -d '{"items": ["burger", "fries"], "pickup_time": "2025-09-26T12:30:00Z", "VIP": true}'
```

| Field         | Type             | Rules                                                                 |
|---------------|------------------|-----------------------------------------------------------------------|
| `items`       | array of strings | required, 1–50 non-empty items                                        |
| `pickup_time` | string           | required, ISO-8601 (`2025-09-26T12:30:00Z`, `…+02:00`, optional ms) |
| `VIP`         | boolean          | optional, default `false`; lower-case `vip` is accepted too           |

**`201 Created`**: the order was accepted

```json
{
  "data": {
    "id": 1,
    "items": ["burger", "fries"],
    "pickup_time": "2025-09-26T12:30:00Z",
    "VIP": true,
    "status": "active",
    "created_at": "2026-12-14T17:23:51Z",
    "completed_at": null
  }
}
```

**`429 Too Many Requests`**: the kitchen is full and the order is not VIP. The response includes a `Retry-After` header and a suggested pickup time:

```http
HTTP/1.1 429 Too Many Requests
Retry-After: 60
```
```json
{
  "message": "The kitchen is at full capacity. Please try again later or choose a later pickup time.",
  "active_orders": 5,
  "capacity": 5,
  "retry_after_seconds": 60,
  "suggested_pickup_time": "2026-12-14T17:25:51Z"
}
```

**`422 Unprocessable Content`**: validation errors, in Laravel's standard `errors` format.

### `GET /orders/active`: list active orders

Returns the orders currently being prepared, **in kitchen priority order**: VIP first, then earliest pickup time, then first come, first served.

```bash
curl http://localhost:8000/orders/active
```
```json
{
  "data": [
    { "id": 6, "items": ["steak"], "pickup_time": "2026-12-14T18:00:00Z", "VIP": true,  "status": "active", "...": "..." },
    { "id": 2, "items": ["burger"], "pickup_time": "2025-09-26T12:30:00Z", "VIP": false, "status": "active", "...": "..." }
  ],
  "meta": { "active_count": 2, "capacity": 5 }
}
```

### `POST /orders/{id}/complete`: complete an order

```bash
curl -i -X POST http://localhost:8000/orders/1/complete
```

| Status            | When                                                        |
|-------------------|-------------------------------------------------------------|
| `200 OK`          | Order completed, a kitchen slot is free (body: the order)   |
| `404 Not Found`   | No order with this id: `{"message": "Order not found."}`    |
| `409 Conflict`    | The order was already completed                             |

---

## Design

```
app/
├── Http/Controllers/OrderController.php   thin: validate → call service → render
├── Http/Requests/StoreOrderRequest.php    input validation and normalisation
├── Http/Resources/OrderResource.php       response shape
├── Services/KitchenService.php            ALL business rules
├── Models/Order.php                       Eloquent model + active / priority scopes
├── Enums/OrderStatus.php                  active | completed
├── Jobs/AutoCompleteOrder.php             background "kitchen finished" simulation
└── Exceptions/                            KitchenFull (429), OrderAlreadyCompleted (409)
config/kitchen.php                         N, prep time, auto-complete switch
```

`KitchenService` holds every business rule and receives its settings through the constructor, so tests create it directly with any capacity or prep time.

### Key decisions

**1. The capacity check is race-free.**
A plain "count active orders, then insert" has a race: two requests can both see 4/5 active orders and both get accepted. Here the count and the insert run in **one transaction that takes the write lock first**:

- SQLite: `transaction_mode = IMMEDIATE` (in `config/database.php`), so `BEGIN IMMEDIATE` takes the write lock at the start of the transaction. `busy_timeout` makes other writers wait instead of failing.
- MySQL: the same code adds `SELECT … FOR UPDATE` on the indexed `status` column, which locks that range.

`tests/Feature/ConcurrentOrdersTest.php` proves it: 20 forked processes place an order at the same instant against a shared SQLite file, and **exactly 5 are accepted**. With SQLite's default `DEFERRED` mode the same test fails: most of the concurrent requests crash with `database is locked`. You can see this with `DB_TRANSACTION_MODE=DEFERRED vendor/bin/phpunit --group concurrency`.

**2. Completion is also race-free.** `complete()` runs one conditional `UPDATE … WHERE status = 'active'`. If a manual completion and the auto-complete job hit the same order at once, only one succeeds; the other gets `409`, or quietly does nothing in the job.

**3. VIP orders bypass the limit but still count as active.** A VIP order takes a kitchen slot, so the active count can go above N. Regular orders are accepted again only once the count drops below N.

**4. Priority queue.** The spec has non-VIP orders rejected rather than queued, so the "priority queue" is the order in which the kitchen works: `GET /orders/active` sorts VIP first, then pickup time, then id. A composite index `(status, is_vip, pickup_time)` serves both this listing and the capacity count.

**5. Next available pickup time.** Each active order is expected to be ready `KITCHEN_PREP_SECONDS` after it was placed. With A active orders and capacity N, (A − N + 1) orders must finish before a new one fits. So:

- *next slot* = expected ready time of the (A − N + 1)-th oldest active order (never in the past)
- *suggested pickup* = max(requested pickup time, next slot + prep time)
- `Retry-After` = seconds until the next slot

**6. Background processing.** Each accepted order dispatches a delayed `AutoCompleteOrder` job to the database queue; a worker runs it. Running it twice is harmless: it does nothing if the order is already completed or no longer exists.

### Assumptions

- **Pickup times in the past are accepted.** The spec's own sample (`2025-09-26T12:30:00Z`) is in the past, so rejecting past dates would reject the documented example. The value must still be a strict ISO-8601 date-time and is stored in UTC.
- **`429` reason phrase.** The spec calls 429 "Too Many Orders"; the standard reason phrase is "Too Many Requests". The status code is the same, and the response body explains the cause.
- **`VIP` key.** The upper-case `VIP` from the spec is the canonical field; lower-case `vip` is accepted as an alias, and responses use `VIP`.
- **Completing twice** returns `409 Conflict`. The spec only defines 200 and 404, and a conflict is more useful to clients than reporting success again.
- No authentication, as the spec doesn't require any.

---

## Tests

47 tests run on in-memory SQLite (plus a file-based SQLite database for the concurrency test):

| Suite                                  | Covers                                                                                         |
|----------------------------------------|------------------------------------------------------------------------------------------------|
| `tests/Unit/KitchenServiceTest`        | capacity, VIP bypass, completion, priority ordering, next-slot and suggestion maths, job dispatch |
| `tests/Unit/AutoCompleteOrderTest`     | the job completes active orders and does nothing otherwise                                    |
| `tests/Feature/OrderApiTest`           | every endpoint and status code (201 / 429 / 422 / 200 / 404 / 409), validation cases, end-to-end flow |
| `tests/Feature/ConcurrentOrdersTest`   | 20 concurrent processes racing for 5 slots (needs `pcntl`; skipped without it)                |

GitHub Actions runs the suite on every push (`.github/workflows/tests.yml`).

---

## With more time

- **Real queueing instead of rejection.** Hold rejected orders in a `queued` state and promote them (VIP first) when a slot frees up, so customers don't have to retry.
- **Capacity by pickup time.** Spread orders across time windows by pickup time instead of only counting orders active right now.
- **Production setup:** MySQL/PostgreSQL, PHP-FPM + nginx or Octane instead of the built-in server, Redis queue, and Supervisor for the worker.
- **API hardening:** authentication, rate limiting per client, `Idempotency-Key` support on `POST /orders`, an OpenAPI spec, and pagination for the active list.
- `GET /orders/{id}` so customers can poll their order's status.
