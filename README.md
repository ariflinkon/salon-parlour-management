# সেলুন ও পার্লার (Salon & Parlour)

Cloud software for salons and beauty parlours in Bangladesh: booking board, walk-in tokens, online booking page, bridal files with quotations, home service, bills, packages and memberships, stock, commission and wages, cash, expenses and profit, and several branches. Sold on geckox.net under a name, logo and colours of its own.

- **Server:** Laravel 13, PHP 8.3, MySQL or MariaDB. Runs on shared hosting. The built app is committed, so the server never needs Node.
- **App:** React and TypeScript in `ui/`, one page that also opens without internet. The phone app (Capacitor, `ui/android` and `ui/ios`) is built from the same source: [docs/app-bn.md](docs/app-bn.md) (Bangla).
- **Accounts and packages:** geckox.net. There is no sign-in, registration or payment for a package here. See [docs/hub.md](docs/hub.md).
- **Setting up a server:** [docs/deploy-bn.md](docs/deploy-bn.md) (Bangla).
- **What is tested and what is not yet:** [docs/obostha-bn.md](docs/obostha-bn.md) (Bangla).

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
npm run app -- android             # the phone app, Node 24; then ./gradlew assembleDebug in ui/android
php artisan salon:check            # locks, accounts and settings of a server; only reads
```

Commit `public/build` together with a change in `ui/`. GitHub checks that they belong together.

## Rules that do not change

1. **One salon never sees another.** Every model of a salon has a global scope. Without a salon in context a query throws; it never returns everything.
2. **Money is whole poisha.** `ledger`, `payments`, `refunds`, `stock_moves`, `advance_moves`, `commission_rates`, `commission_lines`, `pass_moves`, `point_moves`, expenses, cash counts, pay entries, staff payments and `audits` only grow: the models and database triggers refuse a change. A bill is voided, never deleted.
3. **Nobody is booked twice.** `busy_slots` has the primary key (kind, target, five minutes). The second device is refused by the database, whatever the app thought.
4. **An advance is a debt, not income.** It becomes income with the bill.
5. **Roles are checked on the server.** Staff get no phone number, customer list or total, in no answer of the API.
6. **Automatic WhatsApp, SMS and e-mail are off and invisible**, and calls for them are refused, until the super admin opens them. Nothing is ever sent from GeckoX's own number.
7. **Pictures of customers never go to an AI.** Booking by voice sends one sentence without telephone numbers; it is off until the super admin opens it.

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
| Stock below zero | Allowed and shown in red as long as nothing at all was entered: a sale at the counter does not stop because a delivery was not written down. The delivery then settles it, with its cost. |
| A bill made offline | Keeps its own time, up to one week back, and gets its number when it arrives. It counts for whoever is signed in when it is sent. |
| An offline booking whose time was taken meanwhile | Stays under "পাঠানো বাকি" with the reason, until a person gives another time or deletes it. |
| The same TrxID twice | Refused. |
| What reception sees | The day sheet of today only, and no refund or void. |
| A phone number typed into a note | Is masked for staff. |
| Package has ended | Everything can be read and printed; writing is refused until it is renewed. |
| A host that does not allow triggers | The app still refuses every change to a ledger. `salon:check` says that the second lock is missing. |
| How is a bridal file billed? | One bill for each event, on its day. Until then the money is a debt of the salon and belongs to the file, apart from other advances of the customer. |
| May a file be booked or paid before the customer agrees? | No. She agrees on the page of the quotation, or the counter reads the terms out and writes it down. The whole agreement is kept with the time. |
| What needs a new consent? | Another price, date, service, instalment or term. Another hour on the same day or another person of the team does not. |
| Half of a file is free, half is not | Nothing is booked, and the message names the event that does not fit. |
| Which events count for the limit of brides a day? | Holud, akd, wedding and reception. A trial or mehedi does not take the whole team. |
| Discount of a file | Shared over its events by price, in whole taka. Travel is never discounted and is nobody's share. |
| A file is cancelled | The owner or manager decides by the terms what is kept, which makes a bill, and what is returned. The rest stays as an ordinary advance. |
| How long is a member of staff taken by a home visit? | For the work and the way there and back. No chair is taken. |
| When do staff see the address? | From the day before to the day after, with phone numbers masked. In an emergency they call the person the owner has named. |
| Pictures of a look the bride likes | Encrypted, without an address. Staff see them only when they work on her. |
| What is commission taken of? | The price after the discount; before it, if the owner chooses so in the settings. A price typed below the list counts as a discount. A change of the setting counts for later bills. |
| Two rates fit one service | The most exact one: a person before everybody, a service before its category before all. |
| A rate is changed for days that are over | At most back to the first of last month. The bills since then get lines with the difference; nothing written is changed. |
| Refund or void after commission was given | A refund lowers it by the same part on the day of the refund, a void takes it back. |
| A refund or an offline bill comes after the slip was approved | It goes on the next slip. A slip takes all commission, tips and bonuses until the end of its month that no slip has had yet. |
| Target | On the sales of a month, less discounts and refunds, on top of the commission. Shared work counts by share. |
| A day of absence | A thirtieth of the salary, half a day the half. A day without any mark is never taken off, only counted and shown. |
| Overtime | Staying longer is only proposed. It is paid when the owner or manager writes down the minutes. |
| More was taken off than earned | The slip is zero and the rest is an advance of the next month. |
| A slip was wrong | It is voided and made again. A payment on it is taken back first, and a later slip is voided first. |
| Who sees wages? | The owner, and each person their own. A manager only if the owner allows it, and never settles their own. |
| Where do staff clock in? | On the device at the counter. On their own phone only if the owner opens that. |
| Leave is approved and there are bookings | They stay, and the list of them is shown so that they are given to somebody else. New ones are refused. |
| Which hours count for a day? | A shift given for that day, then the person's own week, then the opening hours. |
| Rating | One for each bill, within 30 days, by a link without prices. It cannot be changed. Staff do not see it. |
| Work is done again | It is written on the bill with a reason, and the owner decides whether the commission moves to whoever did it again. |
| "Came back" | Customers with a later bill on another day, by the person who had served them. |
| How is stock counted? | In pieces, grams or millilitres, to a thousandth. Selling always takes whole, unopened packs. The unit and the size of a pack stay once stock was entered. |
| Which goods go out first? | The batch that expires first. For work an open pack goes before a closed one, and the next pack is opened by itself. |
| Until when is an open pack good? | The earlier of the expiry of the batch and the day it was opened plus the days good after opening. |
| Only expired goods are left | Neither sold nor used, online or offline, whatever the role. An offline bill is judged by its own day. |
| What did a service cost? | The cost of the very batches that went into it. The last of a batch takes the rest of its price, so nothing is lost by rounding. |
| Who weighs? | Nobody has to: the bill uses the recipe. Staff may weigh at the end of the work, and the counter may correct it on the bill. |
| Much more was used than the recipe says | Above 20 % (changeable) it needs a reason and is listed for the owner. |
| A bill with weighed colour is voided | The colour is gone, so the weighed amount waits for the next bill. What was only taken by recipe goes back. |
| Transport and discount of a purchase | Shared over its goods by price, so that the cost of a service is right. |
| A purchase was wrong | It can be voided until something of it was sold, used or opened. Money already paid stays as credit with the supplier. |
| Rent and deposit | The rent is income when the things are handed out. The deposit is a debt until they are back; damage is taken from it, and more than it becomes a due bill. |
| One thing rented twice | Refused by the database for each day. Coming back early frees the days from tomorrow. |
| Who sees what goods cost? | The owner and the manager. Reception sees what is in stock and does the rentals; staff see only names for weighing. |
| Pictures of receipts and licences | Encrypted, and part of the storage of the package. The menu warns 30 days before a licence ends. |
| What is the prepaid wallet? | The advance of the customer. A large top-up may give extra points; returning the money takes the same part of them back. |
| Loyalty points | One point is ৳1 off a later bill. They are a promise and not money, so they are not in the accounts. Referral points come with the first bill of the new customer. |
| Packages, memberships, gift cards and VAT on them | Sold on a bill, never discounted, and a debt until the service is given. A membership is earned day by day; what is left of an expired package becomes income then. VAT falls on the service, not on the sale. |
| A package is given back | By the owner or manager, for what is unused. It is voided only when nothing was used. |
| A membership and an offer fit the same bill | The better of the two counts, never both. Then points, then a discount by hand; only the last counts toward the limit of the role. |
| A member is served without internet | The counter takes the discount if it knew of the membership. If it did not, the full price stays. |
| VAT | Off. The owner turns it on, chooses the rate, and whether prices include it. Handing it over is written as an expense against what is owed. |
| Allergy, skin, formulas and patch tests | Encrypted. Staff see them only for a person they work on that day, with numbers masked. |
| Before and after pictures | Only with consent, which says record or promotion. The booking page shows one only with consent for promotion and when it was chosen. Taking the consent back hides it at once. At most 60 for a customer. |
| Who is on the list "not here for long"? | No bill for 60 days (changeable), and has a number, wants offers, is not blocked and has no booking ahead. "Time again" goes by the days written on the service. Each message is sent by a person from their own WhatsApp. |
| Visits of a customer | Bills that were not voided. |
| The first cash count | Is the opening money. Every later difference is written as short or over. |
| Whose expenses may reception write? | Today's, paid from the drawer. Others are written by the owner or manager. A wrong one is undone by a second row. |
| When is a cheque money? | When the bank has cleared it. A cheque of a customer then pays the oldest dues first; the rest is an advance. |
| Shares of partners | Must add up to 100 %. The profit of a finished month is shared once, and that can be taken back. |
| Profit by service, person, chair and branch | Sales less materials and commission. Rent and salaries are not divided, since that would be a guess. The profit of the running month says that wages are not in it yet. |
| Branches | Each has its own board, cash, stock and people. Customers, services, packages and offers are shared. The owner goes from one to the other; everybody else stays in theirs. |
| Somebody goes to another branch | Only when no booking is ahead. Goods go in unopened packs with their batch, expiry and cost. |
| What is the owner told of? | Voids, refunds, discounts from 20 %, a drawer that is ৳100 off, and undone expenses; not of what they did themselves. |
| Excel | Only the owner. A file is checked first and saved with a second press; what is wrong is listed by line. |
| Daily backup | The whole database, sealed with `APP_KEY`, kept 14 days on the same server. It must be copied elsewhere too, and pictures are not in it. |
| How does the owner sign in on the phone app? | In the browser of the phone, since Google and Facebook refuse windows inside an app. The app gets a code that works once, for two minutes, and only together with a secret it kept to itself (PKCE). |
| Where are the keys of the app? | In the Keystore or Keychain. The offline store is encrypted, and Android makes no backup of it. |
| App lock | Off until somebody sets a PIN on the page "এই ডিভাইস". It asks after a minute in the background; five wrong tries sign out. |
| What do notifications say? | Never the name or number of a customer. The owner hears of notices, the counter of online requests, staff of their own work today and tomorrow. |
| Receipts from the app | Drawn as a picture, because small printers know no Bangla letters. Android prints by classic Bluetooth, the iPhone only by Bluetooth LE. |
| Buying or renewing a package in the app | Not possible there; the rules of the stores do not allow such links. |
| Does a booking by voice book anything? | No. It fills in the form, and a person confirms. What was said is not kept, only that it was used, for the monthly limit. |
| Which AI? | Claude (`VOICE_MODEL`, by default `claude-opus-5-6`), with an account of the product. Without a key it cannot be switched on. Demo salons do not get it. If the model declines to answer, another Claude model is asked by the service itself. |
| How is the forecast made? | What is booked, plus what usually still came in from that far ahead on the same weekday in the last eight weeks, later weeks counting more. No AI company is asked. The page says how far off it was in the last four weeks. |
| Feasts in the forecast | Only pointed out, not in the numbers. Eid is reckoned and can be a day off. |
