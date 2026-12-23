# marketplace-stock-php

One stock, sold on Shopify, eBay and Amazon at the same time. This is a small, working
example of two parts that are easy to get wrong:

- two orders for the last item arrive together and both are accepted
- the same webhook is delivered twice and takes stock twice

Plain PHP 8.3+ (mysqli, mbstring) and MariaDB 10.11+. No framework, no Composer packages.

## How it works

`public/shopify-orders.php` receives the Shopify `orders/create` webhook, checks the HMAC
signature over the raw body and reserves the stock. It does not call other channels.

`src/StockReservation.php` does the reservation in one transaction:

1. Add up the quantities per SKU and sort the SKUs.
2. Lock each product row with `SELECT ... FOR UPDATE`, in that order.
3. Decide: `reserved`, `out_of_stock` or `unknown_sku`. All lines are reserved or none.
4. Insert the order, lower the stock and queue the new quantity for the other channels.

`bin/push-stock.php` sends the queue. Run it from cron, as many copies as you like.

## Why it does not oversell

- **Row locks.** The second order waits at step 2 and then reads the stock the first one left.
- **Fixed lock order.** Orders for A+B and B+A lock A first, so they wait for each other
  instead of deadlocking. A deadlock or lock timeout that still happens restarts the
  transaction, three attempts at most. After that the webhook answers 500 and Shopify retries.
- **Unique key on channel and order id.** A second delivery hits the key and gets a 200 with
  `"duplicate": true`. There is no "does it exist" query first, because two deliveries could
  both get "no". The order id is used and not `X-Shopify-Webhook-Id`, because two
  subscriptions to the same topic send different webhook ids for one order.
- **`CHECK (available >= 0)`** as a last line of defence against other code that writes stock.

## The channel queue

There is one row per channel and product with the latest quantity, not a list of changes.

- A worker leases a row with `FOR UPDATE SKIP LOCKED`, commits, and only then calls the
  channel. No lock is held during the call. If the worker dies, the lease ends after 120
  seconds and another worker takes the row.
- Every change raises `version`. If it moved during the call, the row stays pending and the
  new quantity is sent next.
- Errors are retried after 30, 60, 120 and 240 seconds. The fifth one sets `failed` and keeps
  the reason in `last_error`. The next stock change starts again with fresh attempts.

## Run it

These commands assume that root can log in without a password. Many installations do not
allow that. In that case use another user that may create databases: replace `-u root` with
`-u <user> -p` and set `DB_USER` and `DB_PASSWORD` below to match.

```sh
mariadb -u root -e 'CREATE DATABASE stock; CREATE DATABASE stock_test'
mariadb -u root stock < sql/schema.sql
mariadb -u root stock -e "INSERT INTO products VALUES ('MUG-01', 5)"

export DB_HOST=127.0.0.1 DB_USER=root DB_PASSWORD= DB_NAME=stock
export SHOPIFY_WEBHOOK_SECRET=local-secret
php -S 127.0.0.1:8000 -t public
```

`DB_PORT` and `DB_SOCKET` are optional. Send an order from a second terminal with the same
variables:

```sh
BODY='{"id": 1001, "line_items": [{"sku": "MUG-01", "quantity": 2}]}'
SIGNATURE=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac "$SHOPIFY_WEBHOOK_SECRET" -binary | base64)
curl -d "$BODY" -H 'Content-Type: application/json' -H "X-Shopify-Hmac-Sha256: $SIGNATURE" \
  http://127.0.0.1:8000/shopify-orders.php

php bin/push-stock.php
```

## Tests

```sh
DB_NAME=stock_test php tests/run.php
```

The tests need a real MariaDB. They drop and create the tables, so they refuse to run unless
the database name ends in `_test`. Parallel tests start separate PHP processes that connect
first and then all begin at the same moment.

- 20 processes want the last 5 items: 5 are accepted, 15 refused, stock ends at 0.
- Control: the same 20 processes run a version without the lock (`tests/NaiveReservation.php`).
  It accepted between 14 and 20 orders for 5 items on my machine. If it ever stops
  overselling, the test fails, because then the processes did not really overlap.
- The same order 10 times at once: one order, stock lowered once.
- A forced deadlock, a lock timeout, a worker that dies during a call, a sale during a call,
  and 4 workers that share 60 updates without sending one twice.
- Signature, method and payload checks as real HTTP requests to PHP's built-in server.

The whole suite takes a few seconds.

## Not included

- Real Shopify, eBay and Amazon clients. `ChannelClient` is the interface and `ConsoleClient`
  prints what would be sent.
- Cancellations, refunds, restocking, and what to do with an order that is `out_of_stock` or
  `unknown_sku`. One unknown SKU leaves the whole order unreserved and stock for known
  products stays the same. An order like this needs an alert.
- Order intake from eBay and Amazon. `StockReservation` takes any channel, but only the
  Shopify endpoint exists.
- Reconciliation. Channels receive absolute quantities, so a push can overwrite a sale that
  this code has not heard of yet, and that channel then stays too high until the next push. A
  live shop needs a periodic comparison, and compare-and-set where the channel's API offers it.

## License

MIT
