# সেলুন ও পার্লার (Salon & Parlour)

Cloud software for salons and beauty parlours in Bangladesh: booking board, walk-in tokens, online booking page, bills and day sheet. Sold on geckox.net under a name, logo and colours of its own.

- **Server:** Laravel 13, PHP 8.3, MySQL or MariaDB. Runs on shared hosting. The built app is committed, so the server never needs Node.
- **App:** React and TypeScript in `ui/`, one page that also opens without internet. The phone app of phase 6 will use the same source.
- **Accounts and packages:** geckox.net. There is no sign-in, registration or payment for a package here. See [docs/hub.md](docs/hub.md).
- **Setting up a server:** [docs/deploy-bn.md](docs/deploy-bn.md) (Bangla).

## Development

```bash
composer install && cp .env.example .env && php artisan key:generate
php artisan migrate && php artisan salon:demo      # two demo salons, PIN of everybody: 1234
cd public && php -S 127.0.0.1:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
```

With `SALON_DEMO=true`, open `/demo/ladies` or `/demo/gents`; `?as=manager`, `reception` or `staff` shows another role.

```bash
php artisan test                   # SQLite; the race test needs MySQL (DB_CONNECTION=mysql …)
vendor/bin/pint --test
cd ui && npm ci && npm test && npm run build
php artisan salon:check            # locks, accounts and settings of a server; only reads
```

Commit `public/build` together with a change in `ui/`. GitHub checks that they belong together.

## Rules that do not change

1. **One salon never sees another.** Every model of a salon has a global scope. Without a salon in context a query throws; it never returns everything.
2. **Money is whole poisha.** `ledger`, `payments`, `refunds`, `stock_moves`, `advance_moves` and `audits` only grow: the models and database triggers refuse a change. A bill is voided, never deleted.
3. **Nobody is booked twice.** `busy_slots` has the primary key (kind, target, five minutes). The second device is refused by the database, whatever the app thought.
4. **An advance is a debt, not income.** It becomes income with the bill.
5. **Roles are checked on the server.** Staff get no phone number, customer list or total, in no answer of the API.
6. **Automatic WhatsApp, SMS and e-mail are off and invisible**, and calls for them are refused, until the super admin opens them. Nothing is ever sent from GeckoX's own number.

## Small decisions

| Question | Decision |
|---|---|
| Who uses the geckox.net account? | Only the owner. Everybody else enters a PIN on a device that the owner has let in once with a code. |
| Can one sign in with a PIN without internet? | No. Whoever is signed in goes on working. |
| What does colour setting time block? | The chair for the whole time, the person only for the work before and after. |
| Does an online request hold the time? | No. It is checked again, and held, when the salon accepts it. |
| Bookings outside the working hours? | The counter may, the online page may not. |
| A booking is dragged to another person and its chair is taken then | Another free chair of the same kind is taken, and the message names it. On the chair view the chair stays as chosen. |
| Selling below the list price | Counts toward the discount limit of the role. The owner has no limit. |
| Stock below zero | Allowed and shown in red. A sale at the counter does not stop because a delivery was not entered. |
| A bill made offline | Keeps its own time, up to one week back, and gets its number when it arrives. It counts for whoever is signed in when it is sent. |
| An offline booking whose time was taken meanwhile | Stays under "পাঠানো বাকি" with the reason, until a person gives another time or deletes it. |
| The same TrxID twice | Refused. |
| What reception sees | The day sheet of today only, and no refund or void. |
| A phone number typed into a note | Is masked for staff. |
| Package has ended | Everything can be read and printed; writing is refused until it is renewed. |
| A host that does not allow triggers | The app still refuses every change to a ledger. `salon:check` says that the second lock is missing. |
