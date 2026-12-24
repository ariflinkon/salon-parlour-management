# মোবাইল অ্যাপ

ওয়েবের কোড থেকেই Android ও iPhone অ্যাপ তৈরি হয় (`ui/` ফোল্ডার, Capacitor)। অ্যাপের ভেতরে শুধু পাতাগুলো থাকে, সব তথ্য আসে `https://geckox.net/salon` থেকে। তাই আগে ওয়েব অ্যাপ সার্ভারে বসাতে হবে ([deploy-bn.md](deploy-bn.md)), তারপর অ্যাপ কাজ করবে।

অ্যাপের আইডি `bd.salonparlour.app`। **স্টোরে একবার প্রকাশ করলে এই আইডি আর বদলানো যায় না।** অন্য আইডি চাইলে প্রকাশের আগেই `ui/capacitor.config.ts`, `config/salon.php`, `ui/android` ও `ui/ios`-এ একসাথে বদলাতে হবে।

## Android: ট্রায়াল APK

GitHub-এ `ui/` ফোল্ডারে কিছু বদলালেই নিজে থেকে APK তৈরি হয়:

1. রিপোর **Actions**, **phone app** খুলুন, সবচেয়ে উপরের রানে ঢুকুন।
2. নিচে **Artifacts** থেকে `salon-test-apk` নামান, zip খুলে `app-debug.apk` ফোনে পাঠান।
3. ফোনে ফাইলটি খুলে ইনস্টল করুন। প্রথমবার "অজানা উৎস" অনুমতি চাইবে।

অন্য সার্ভারের জন্য বানাতে: Actions, phone app, **Run workflow**, `server` ঘরে ঠিকানা দিন (যেমন `https://test.example.com/salon`)। এই APK সবার জানা একটি পরীক্ষার চাবি দিয়ে সই করা, তাই শুধু পরীক্ষার জন্য। কাস্টমারকে দেবেন না।

নিজের কম্পিউটারে: Node 24, Java 21 ও Android Studio লাগবে।

```bash
cd ui && npm ci && npm run app -- android
cd android && ./gradlew assembleDebug
```

## Google Play-তে দেওয়া

1. নিজের একটি চাবি বানান, আর ফাইল ও পাসওয়ার্ড নিরাপদে রাখুন। হারালে নতুন সংস্করণ দেওয়া কঠিন হবে।

   ```bash
   keytool -genkeypair -v -keystore store.jks -alias salon -keyalg RSA -keysize 2048 -validity 10000
   ```
2. GitHub রিপোর Settings, Secrets and variables, Actions-এ চারটি secret দিন: `ANDROID_KEYSTORE` (`base64 -w0 store.jks`-এর লেখা), `ANDROID_KEYSTORE_PASSWORD`, `ANDROID_KEY_ALIAS`, `ANDROID_KEY_PASSWORD`।
3. পরের রানে `salon-store` নামে একটি `.aab` ফাইল পাওয়া যাবে। সেটি Play Console-এ দিন।
4. Data safety ফর্মে জানান: নাম, ফোন নম্বর ও ছবি আপনার সার্ভারে যায়; ভয়েস বুকিং চালু থাকলে বলা কথা ফোনের speech সেবায় ও AI সেবায় যায়।

## iPhone

প্রজেক্ট তৈরি আছে `ui/ios` ফোল্ডারে। আসল iPhone-এ চালাতে Mac, Xcode ও বছরে ৯৯ ডলারের Apple Developer অ্যাকাউন্ট লাগবে।

```bash
cd ui && npm ci && npm run app -- ios
open ios/App/App.xcodeproj
```

Xcode-এ App, Signing & Capabilities-এ নিজের Team বাছুন, তারপর Product, Archive। App Store-এ দেওয়ার সময় মনে রাখুন:

- Apple এনক্রিপশন নিয়ে জিজ্ঞেস করবে। অ্যাপ ফোনের ভেতরের তথ্য তালাবদ্ধ রাখতে সাধারণ এনক্রিপশন (SQLCipher) ব্যবহার করে।
- Google ও Facebook দিয়ে লগইন থাকলে Apple "Sign in with Apple" চাইতে পারে, আর অ্যাকাউন্ট মুছে ফেলার উপায়ও দেখতে চায়। দুটোই geckox.net-এর লগইনের অংশ, এই অ্যাপে নেই।
- যাচাইয়ের জন্য Apple-কে একটি চালু অ্যাকাউন্ট দিতে হবে।

প্যাকেজ কেনা বা নবায়নের লিংক অ্যাপে নেই, কারণ স্টোরের নিয়মে তা আটকে যেতে পারে। সেটি ওয়েবসাইট থেকে হয়।

## নোটিফিকেশন

এগুলো ছাড়াও অ্যাপ চলে, তখন অ্যাপে নোটিফিকেশনের বোতাম দেখা যায় না।

**Android (Firebase, বিনামূল্যে)**

1. [console.firebase.google.com](https://console.firebase.google.com)-এ প্রজেক্ট খুলে `bd.salonparlour.app` নামে Android অ্যাপ যোগ করুন।
2. `google-services.json`-এর পুরো লেখা GitHub secret `GOOGLE_SERVICES_JSON`-এ দিন, তারপর নতুন APK বানান।
3. Project settings, Service accounts থেকে নতুন private key নামিয়ে সার্ভারে public ফোল্ডারের **বাইরে** রাখুন, আর `.env`-এ লিখুন `FCM_FILE=/home/…/firebase.json`।

**iPhone**

1. Apple Developer, Keys থেকে APNs চাবি (`.p8`) বানান, সার্ভারে public ফোল্ডারের বাইরে রাখুন।
2. `.env`-এ দিন `APNS_FILE`, `APNS_KEY_ID`, `APNS_TEAM_ID`। Xcode থেকে সরাসরি চালানো অ্যাপের জন্য `APNS_SANDBOX=true`, স্টোর বা TestFlight-এর জন্য `false`।

এরপর `php artisan config:cache`। নোটিফিকেশনে কাস্টমারের নাম বা নম্বর কখনো থাকে না।

## অ্যাপে যা আছে

| কাজ | কীভাবে |
|---|---|
| মালিকের লগইন | ফোনের ব্রাউজারে geckox.net-এর লগইন (Google, Facebook, ইমেইল) খোলে, শেষে অ্যাপে ফিরে আসে |
| কর্মচারীর লগইন | মালিকের দেওয়া কোডে ফোন একবার যুক্ত হয়, তারপর নাম ও PIN |
| অ্যাপ লক | "এই ডিভাইস" পাতায়: PIN, সাথে আঙুলের ছাপ বা চেহারা। এক মিনিট আড়ালে থাকলে আবার চায়, ৫ বার ভুল হলে বের করে দেয় |
| রসিদ ছাপানো | Android: ফোনের Bluetooth সেটিংসে প্রিন্টার pair করে "এই ডিভাইস" পাতায় বাছুন, পরীক্ষার ছাপ দিন। iPhone: শুধু Bluetooth LE প্রিন্টার |
| A4 ও লেবেল | ফোনের নিজের প্রিন্টের জানালা দিয়ে |
| ইন্টারনেট ছাড়া | বিল, ওয়াক-ইন ও অপেক্ষমাণ বুকিং ফোনে তালাবদ্ধ SQLite-এ থাকে, সংযোগ ফিরলে যায় |
| ভয়েস বুকিং | সুপার অ্যাডমিন চালু করলে নতুন বুকিংয়ের পাতায় "বলে বুকিং দিন" |

ফোন হারালে মালিক সেটিংস থেকে সেই ডিভাইস বাদ দিলেই সেটি আর ঢুকতে পারবে না, নোটিফিকেশনও পাবে না।

## ভয়েস বুকিং ও পূর্বাভাস চালু করা

দুটোই বন্ধ থাকে এবং পার্লার কিছুই দেখে না। চালু করতে GeckoX Admin, Catalog, Software, Salon & Parlour, **Channel control**:

- **Forecast of busy days:** প্যাকেজ বেছে চালু করুন। খরচ নেই, তথ্য বাইরে যায় না। অন্তত তিন সপ্তাহের বুকিং জমলে সংখ্যা দেখায়।
- **Booking by voice (AI):** আগে [platform.claude.com](https://platform.claude.com)-এ অ্যাকাউন্ট খুলে API key নিয়ে সেখানে দিন, তারপর চালু করুন, আর মাসে কতটি বাক্য তা ঠিক করে দিন। প্রতিটি বাক্যে খরচ হয়। API-র অ্যাকাউন্টেও একটি মাসিক খরচের সীমা দিয়ে রাখুন।

AI সেবায় যায় শুধু বলা কথা (মোবাইল নম্বর বাদ দিয়ে), সার্ভিসের নাম ও যাঁরা কাজ করেন তাঁদের নাম। কাস্টমারের তালিকা, নোট বা ছবি যায় না। বলা কথায় কাস্টমারের নাম থাকলে সেটি বাক্যের অংশ হিসেবে যায়। সেবাটি নিরাপত্তার জন্য কথা ৩০ দিন পর্যন্ত রাখতে পারে। কথা থেকে লেখা বানায় ফোন বা ব্রাউজারের নিজের সেবা (Android ও Chrome-এ Google, iPhone-এ Apple)।

মডেল ঠিক করা আছে `claude-opus-5-6`। কম খরচের অন্য মডেল চাইলে সার্ভারের `.env`-এ `VOICE_MODEL=` দিন, তারপর `php artisan config:cache`।
