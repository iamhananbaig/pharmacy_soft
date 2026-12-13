# Pharmacy POS — Android app

Native Kotlin app (Android 7+, minSdk 24) for phones and handheld POS terminals (Sunmi
and similar). It talks to the same `/api/v1` as the web app; every price, batch and stock
rule is the server's, so the two can't disagree. The receipt is printed as raw ESC/POS from
`EscPos.kt`, a port of `frontend/src/lib/escpos.ts`. **Change both when the receipt layout
changes.**

What it does, by permission:

- **POS** (`sales:create`): scan (camera, built-in scanner, or a keyboard-mode scanner)
  or search, packs and loose units, customer accounts, all enabled payment methods,
  receipts on the built-in or a Bluetooth printer. Deals apply by themselves (with "add 1 more"
  hints); line and bill discounts (% or Rs) — over the branch limit the till asks a manager and
  waits; bills on hold (shared with the web till); items marked "no discount" can't be discounted.
- **Today's sales**: reprint, returns, void / ask to void.
- **Price & stock check**: prices per pack, batches, rack, other branches; low stock and
  expiring lists. With `stock:adjust` a batch can be corrected (damaged, lost, found) or
  written off near expiry; with `stock:levels` the minimum / maximum and rack are set.
- **Receive goods** (`purchases:view`, `purchases:receive` to change): start from a sent
  order or a supplier, scan the delivery (a 2D code fills batch and expiry), check rates,
  post; split a line into another batch; the GRN is goods only (date, discount, notes — the supplier invoice and its advance tax are posted by the accountant on the web); the
  selling price is checked against the new MRP ("Sell at …"). Posted receipts can be reversed.
- **Purchase orders**: what is on order, send to the supplier (share sheet: WhatsApp,
  SMS…), receive, cancel / close. New orders come from the **reorder** list (one draft per
  supplier). Detailed order editing, purchase returns and supplier payments stay on the web.
- **Opening stock** (`stock:opening-import`): count a shelf by scanning each pack and
  typing how many, fix flagged lines, post. Spreadsheet imports are done on the web.
- **Dashboard** (`reports:view`): today and this month against the last period, the last
  30 days, takings, best sellers, what is owed both ways, stock value; one branch or all.
- **Day end** (`reports:view` or `cash:close`): sales, takings, each drawer (count and close
  it here), purchasing, stock losses and what is still open, for any past day; share it
  (WhatsApp…) or print it.
- **Void requests** (`sales:void-approve`).
- **Discount approvals** (`sales:discount-override`): approve or turn down cashiers' discounts;
  managers on the POS screen get a prompt when one is waiting.

The phone registers itself on sign-in (web: Admin → Devices). An admin can lock it to a
branch or block it; the server also refuses app versions older than `android.min_version`.

## Build & install

Needs Android Studio (for its JDK and SDK). From this folder:

```bash
export JAVA_HOME=/opt/android-studio/jbr
./gradlew assembleDebug
adb install -r app/build/outputs/apk/debug/app-debug.apk
```

Release builds are signed with `~/.android-keys/pharmacy-pos.jks` (settings in
`pharmacy-pos.properties`, or point `PHARMACY_POS_SIGNING` at another file). Neither is in
git. **Back the key up**: an update signed with any other key can't be installed over the
app. Version: `./gradlew assembleRelease -PappVersionName=1.2` (versionCode is derived, so
it only goes up).

## Releases (GitHub)

Pushing an `android-vX.Y` tag builds, signs and publishes the APK as a GitHub Release
(`.github/workflows/android-release.yml`, same as mess_soft / task_management):

```bash
git tag -a android-v1.1 -m "What changed, one line per item"
git push origin android-v1.1
```

The release page lists the APK's download link and SHA-256 — paste them into the web app's
**Admin → Devices → app updates** (with the version) and phones update themselves.

**One-time setup** (the key lives only in `~/.android-keys/`, never in git):

```bash
# 1. The release key (keep the password; back up BOTH files somewhere safe)
PW=$(openssl rand -base64 24 | tr -d '/+=' | cut -c1-28)
/opt/android-studio/jbr/bin/keytool -genkeypair -keystore ~/.android-keys/pharmacy-pos.jks \
  -alias pharmacy-pos -keyalg RSA -keysize 4096 -validity 10000 \
  -storepass "$PW" -keypass "$PW" -dname "CN=Pharmacy POS, O=Pharmacy, C=PK"
printf 'storeFile=%s\nstorePassword=%s\nkeyAlias=pharmacy-pos\nkeyPassword=%s\n' \
  ~/.android-keys/pharmacy-pos.jks "$PW" "$PW" > ~/.android-keys/pharmacy-pos.properties
chmod 600 ~/.android-keys/pharmacy-pos.*

# 2. The three repository secrets the workflow needs
base64 -w0 ~/.android-keys/pharmacy-pos.jks | gh secret set ANDROID_KEYSTORE_BASE64
printf %s "$PW" | gh secret set ANDROID_KEYSTORE_PASSWORD
/opt/android-studio/jbr/bin/keytool -list -v -keystore ~/.android-keys/pharmacy-pos.jks -storepass "$PW" \
  | awk '/SHA256:/ {print $2; exit}' | tr -d ':' | gh secret set ANDROID_CERT_SHA256

# 3. gh must be allowed to push workflow files (once per machine)
gh auth refresh -h github.com -s workflow
```

Phones that already have a **debug** build installed must uninstall it once before the first
release APK installs (different key). After that, every release updates in place.

## Updates

Upload the APK somewhere reachable and fill in Settings → `android` on the server
(`latest_version`, `download_url`, `sha256`, `notes`, `min_version`; web: Admin → Devices).
The app checks on start (at most every 6 hours) and from ☰ → Check for updates, downloads
the APK, checks its size and SHA-256 and opens Android's installer. Setting `min_version`
makes older apps stop with "Update needed".

## Testing against a local backend

```bash
cd ../api && php artisan serve          # :8000
adb reverse tcp:8000 tcp:8000           # the phone's localhost:8000 → this PC
```

Sign in with server address `http://localhost:8000`. Plain HTTP is allowed only for
`localhost`; real servers must be HTTPS.

To try things that change data without touching the dev database, serve the test
database instead. `artisan serve` does not pass `DB_DATABASE` on to its workers, so use
PHP's server directly:

```bash
cd ../api && DB_DATABASE=pharmacy_test php artisan migrate:fresh --seed
cd public && DB_DATABASE=pharmacy_test php -S 127.0.0.1:8001 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
adb reverse tcp:8000 tcp:8001
```

## Files

| File | What |
|---|---|
| `LoginActivity.kt` | Sign-in, server address, branch pick |
| `BaseActivity.kt` | `ScreenActivity` (insets, top bar, dialogs) and `BaseActivity` (session, server refusals, camera hand-off, printing, ☰ menu, updates) |
| `Ui.kt` | `Fonts`, `Sheet` (bottom sheet / pop-up), `StateView`, buttons, pills, menu rows |
| `Api.kt` / `Session.kt` | JSON client (refresh once, serialised); session with the refresh token encrypted by the Android Keystore |
| `Models.kt` | Money helpers, POS product / cart / quote / receipt models |
| `PosActivity.kt` | The till |
| `SalesActivity.kt` / `VoidsActivity.kt` | Today's sales (reprint, returns, voids); void approval |
| `StockActivity.kt` | Price & stock check, low stock, expiring; batch corrections and stock levels |
| `Inventory.kt` | Shared by the purchasing / stock screens: `Packs` (base units → "2 Box 3 Strip"), status labels, dates, list cards, live-search pickers, form pieces |
| `DocScreen.kt` | `ScanDocActivity`: a document filled by scanning (header, scan box, lines, footer) |
| `ReceivingActivity.kt` / `GrnActivity.kt` | Receive goods list (+ `ListScreenActivity`); one goods-received note |
| `OrdersActivity.kt` | Purchase orders and the reorder list |
| `OpeningStockActivity.kt` | Opening stock counts and the count editor (`OpeningDraftActivity`) |
| `Reports.kt` | `ReportScreenActivity` (branch chips, cards), `DashboardActivity`, `DayEndActivity` |
| `ScanActivity.kt` | Camera scanning (CameraX + ML Kit), `ScanBus`, hand-held scanner broadcasts |
| `EscPos.kt` / `Printers.kt` / `SunmiPrinter.kt` | Receipt encoder; built-in or paired Bluetooth printer |
| `Updater.kt` | Self-update from the server's `android` setting |

## Look and feel

Colours match the web app (`res/values/colors.xml`). Status is always a word on a tinted
pill, never colour alone; touch targets are at least 44dp; quantities are shown in packs,
never raw base units. Font: Plus Jakarta Sans (OFL 1.1) applied at runtime by `Fonts`.
Icons: vector drawables in `res/drawable/ic_*.xml`.
