# সার্ভারে বসানোর নিয়ম (Hostinger)

অ্যাপটি `https://geckox.net/salon` ঠিকানায় চলবে। PHP 8.3 এবং MySQL লাগবে। সার্ভারে Node লাগবে না।

## শুরুর আগে

1. License Panel-এ `geckox-salon` প্রোডাক্টের পরিবর্তন মার্জ করে ডেটাবেস আপডেট দিন।
2. GeckoX Business Hub-এর পরিবর্তন মার্জ করে `php artisan migrate --force` চালান। প্রোডাক্টটি তখনো লুকানো থাকবে।
3. hPanel থেকে সেলুনের জন্য আলাদা একটি MySQL ডেটাবেস ও ইউজার বানান।

## প্রথমবার বসানো

SSH দিয়ে ঢুকে চালান:

```bash
cd ~/domains/geckox.net
git clone <এই রিপোর ঠিকানা> salon-app
cd salon-app
composer install --no-dev -o
cp .env.example .env
php artisan key:generate
```

এবার `.env` ফাইলে লিখুন:

```
APP_URL=https://geckox.net/salon
DB_DATABASE=…
DB_USERNAME=…
DB_PASSWORD=…
SALON_TOOL_SECRET=…
```

`SALON_TOOL_SECRET`-এর জন্য লম্বা একটি এলোমেলো লেখা বানান (`openssl rand -hex 32`)। **একই লেখা GeckoX Business Hub-এর `.env` ফাইলেও দিন।** এটি কাউকে পাঠাবেন না, কোডেও রাখবেন না।

`APP_KEY` আলাদা কোথাও নিরাপদে লিখে রাখুন। এটি হারালে এনক্রিপ্ট করা তথ্য আর খোলা যাবে না।

তারপর:

```bash
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
ln -s ~/domains/geckox.net/salon-app/public ~/domains/geckox.net/public_html/salon
php artisan salon:check
```

`salon:check` প্রতিটি জিনিস দেখে `OK` বা `LOOK` লিখবে। `LOOK` থাকলে নিচেই লেখা থাকে কী করতে হবে। কিছু হোস্টিং ডেটাবেসে trigger বানাতে দেয় না; তখন "The database locks the ledgers" লাইনে `LOOK` আসবে। অ্যাপ তবুও হিসাব বদলাতে বা মুছতে দেবে না, শুধু দ্বিতীয় তালাটি থাকবে না।

## Cron

hPanel, Advanced, Cron Jobs থেকে প্রতি মিনিটে:

```
php ~/domains/geckox.net/salon-app/artisan schedule:run
```

এই একটি লাইনেই রাতের কাজগুলো চলে: মেম্বারশিপের দৈনিক আয়, মেয়াদ শেষ প্যাকেজ আর প্রতিদিন ভোর ৩:১০-এর ব্যাকআপ।

## ব্যাকআপ ও ফেরত আনা

প্রতিদিন পুরো ডেটাবেস `APP_KEY` দিয়ে তালাবদ্ধ হয়ে `storage/app/backups` ফোল্ডারে জমা হয়। ১৪ দিনের পুরনোগুলো নিজে থেকে মুছে যায়। হাতে বানাতে চাইলে `php artisan salon:backup`।

দুটি কথা মনে রাখুন:

- ব্যাকআপ একই সার্ভারে থাকে। সপ্তাহে অন্তত একবার ফাইলটি নিজের কম্পিউটার বা Google Drive-এ নামিয়ে রাখুন।
- ছবি ব্যাকআপ ফাইলে থাকে না। `storage/app` ফোল্ডারটি আলাদা করে কপি করুন।

ফেরত আনতে হলে নতুন খালি ডেটাবেস বানিয়ে, `.env`-এ একই `APP_KEY` রেখে চালান:

```bash
php artisan migrate --force
php artisan salon:restore storage/app/backups/<ফাইলের নাম>
php artisan salon:check
```

যে ডেটাবেসে আগে থেকে তথ্য আছে সেখানে এটি চলবে না, তাই ভুলে কিছু মুছে যাওয়ার ভয় নেই।

## মালিকের ফোনে নোটিফিকেশন

আলাদা কোনো চাবি বসাতে হয় না, অ্যাপ নিজেই বানিয়ে নেয়। মালিক "সতর্কতা" পাতায় গিয়ে "চালু করুন" চাপলেই হয়। সাইট অবশ্যই https হতে হবে। iPhone-এ আগে অ্যাপটি Home Screen-এ যোগ করতে হয়।

## চালু করা

1. `https://geckox.net/salon` খুলে দেখুন।
2. Hub-এর Admin, Catalog, Products-এ "Salon & Parlour" খুলে দাম ও লেখা দেখে নিন।
3. প্রোডাক্টটি চালু (Active) করুন। তখন Products মেনুতে দেখা যাবে।
4. নিজের অ্যাকাউন্ট দিয়ে ৭ দিনের ট্রায়াল নিয়ে একটি বুকিং ও একটি বিল করে দেখুন।

নাম, লোগো ও প্রধান রং বদলাতে: Admin, Catalog, Software, Salon & Parlour, Branding। সেভ করলেই সব কাস্টমার দেখবেন, নতুন করে বসাতে হবে না।

## মোবাইল অ্যাপ, ভয়েস বুকিং ও পূর্বাভাস

অ্যাপ বানানো, স্টোরে দেওয়া, নোটিফিকেশনের চাবি এবং ভয়েস বুকিং চালু করার নিয়ম [app-bn.md](app-bn.md) ফাইলে।

## নতুন সংস্করণ

```bash
cd ~/domains/geckox.net/salon-app
php artisan down
git pull && composer install --no-dev -o
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan up
php artisan salon:check
```

তার আগে hPanel থেকে ডেটাবেসের ব্যাকআপ নিন।

## ডেমো

ডেমো আলাদা সার্ভার বা সাবডোমেইনে রাখুন। সেখানে `.env`-এ `SALON_DEMO=true` দিয়ে `php artisan salon:demo` চালালে `/demo/ladies` ও `/demo/gents` খোলা যাবে। আসল সার্ভারে `SALON_DEMO=false` থাকবে।
