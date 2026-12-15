# Arnold Bulan Mini Grocery: Inventory & POS

Laravel 12 (Blade) with React screens for the cashier, receiving and stock counts. MySQL from XAMPP.

## What's inside

- **Cashier (POS)**: scan with a USB barcode scanner, or type a product name. Rice and other kilo items ask for the weight. Type `3*barcode` to add 3 at once. Cash, GCash or card, discount, change, and a 58mm receipt. Keys: F2 scanner, F8 pay. The menu on the left can be minimized to icons or hidden (Ctrl+B), remembered per device. Voiding a line or clearing the order needs the owner's approval (see **Approvals**), unless an admin is the one logged in. The open order and held sales are saved as they change, in the browser and on the server, so a refresh, a crash or a brownout doesn't lose them. After a brownout the cashier signs in again and the order is back, with a note to check it. A paid order is never brought back. Table Service keeps each table's order its own way. After it, an Undo toast stays up for 8 seconds (Ctrl+Z).
- **POS style** (Setup → POS style): pick the business type and the app recommends one of 8 cashier styles from the CodeWorks POS UI package: *Scan Pro*, *Café Tiles*, *Table Service*, *Self-Order Kiosk*, *Boutique*, *Booking & Services*, *Pocket* and *Counter Classic*. All 8 wear one green brand, with a choice of three greens (*Fresh Green*, *Leaf Green*, *Deep Forest*). The live preview shows the real cashier screen; "Try it live" opens it without saving. The "Which style fits which business?" guide is on the same page. Styles and recommendations are in `config/pos.php`, colors in `resources/js/components/pos/schemes.json`, and the shared cards, order panel and top bar in `resources/js/components/pos/Parts.jsx`. Table Service keeps each table's open order on that device until it is paid.
- **Products**: categories, units (piece, pack, case, kilo), cost and selling price, reorder level. Items with no barcode get an in-store code, and you can print barcode labels. One product can have more than one barcode, each saying how many pieces one scan counts as, so a box barcode adds every piece in the box at the piece price (the product page lists them). Stock stays counted in pieces. A scan that isn't on file during Batch add or Receive delivery can be added to an existing product on the spot. A new product delivered in a box: in Batch add, tick "This barcode is on a box" and enter the pieces inside, and stock gets every piece. Pieces with no barcode of their own get an in-store code to print. **Delete product** (at the bottom of a product's edit page) removes one added by mistake. A product that was ever sold, received, counted or put in a basket is deactivated instead, so its history stays.
- **Promos** (on each product): Buy 1 Take 1, Buy 2 Take 1 or any Buy X Take Y, with an optional end date. The cashier scans every item, free ones included; the free ones come off by themselves, and the screen says when the customer has one more free to pick up. The receipt shows what was free. Not for items sold by weight.
- **Baskets** (Master data → Baskets): several items sold together at one price, such as a gift basket. Each basket has its own barcode (or an in-store code with a printable label) and shows what the customer saves and the profit per basket. At the cashier it scans like an item, or is under "Baskets". Selling one takes each item out of stock; the basket price is shared out by the items' regular prices so reports stay right, and voiding the sale puts every item back. A basket that was sold can only be turned off, not deleted.
- **Batch add** (Products → Batch add): scan items in any order. Scanning an item again adds 1 to its quantity, and a barcode that isn't in the system becomes a new product to fill in. Saving creates the new products and adds all the stock as one delivery. Unsaved scans are kept in that browser if the page is reloaded.
- **Receive delivery**: scan items as they are unpacked. An unfinished delivery is kept in that browser, so it is still there after a refresh, until it is received or cleared. Each delivery line keeps its own expiry date, and "+ another date" splits one item into two, such as boxes that expire differently. A blank date gets a reminder before saving. On a saved delivery's page, dates can be added or corrected, and "Some have another date" moves pieces still on the shelf to their own date. **Photo of receipt** fills the form in from a photo of the supplier's receipt (see **Reading receipts from a photo** below). **Edit delivery** on a saved delivery changes its supplier, invoice number, date, notes and items. Stock moves by the difference, and a line can't go below what was already sold.
- **Stock count**: scan the shelf, one scan per piece. Saving adjusts stock to what was counted.
- **Set all stock**: on Stock counts, change every active product (or one category) to one number, e.g. 100. Saved as a stock count. Owners have it; tick "Set all stock" on User accounts to give it to Cashier + Inventory staff, or untick it to take it away.
- **Fix a batch** (on a product's page under "Stock by delivery", or on Reports → Expiring, click **Fix**): change a batch's expiry date if it was entered wrong, correct how many of that batch are left, or remove the whole batch from stock (expired, damaged). The Expiring report also has a one-click **Remove** for each batch. Every change goes into the stock history with the reason and who did it. Admins only.
- **Adjust stock** (on each product): enter what is really on the shelf and a reason, such as damaged or expired. Stock and expiry lots follow, and the stock history records the change, the reason and who made it. Admins only.
- **Dashboard**: a greeting with what needs attention, then charts for transactions per day and top sellers, each with a table view. A recent sales table for today, this week or this month, with filter, paging and CSV export, and a side rail with this week's deliveries and expiring lots, items expiring soon and low stock.
- **Product search with suggestions** (the search box in the owner's top bar, Ctrl+K): type part of a name or the start of a barcode, and matching products drop down with barcode, price and stock (`resources/js/searchSuggest.js`). Use the arrow keys and Enter, or tap one to open it. Enter with a full barcode goes straight to that product; otherwise Enter shows every result.
- **Look of the admin pages**: a blue brand with a sidebar that collapses to icons and a light or dark theme, both remembered per device (buttons in the top bar). Colors are set in `resources/css/app.css`.
- **Reports**: sales by day, category and product; inventory value; expiring items; full stock movement history. Inventory value also takes dates (last 30 days by default): it shows the profit made in those dates, how long each item's stock lasts, and an estimate of the profit today's stock should make in the rest of the month and the next 30 days at that selling speed.
- **Approvals** (owner: the top of the Dashboard, or Operations → Approvals): a cashier's voids and returns need the owner's OK. This covers a line or the whole order on the cashier screen, a return, and voiding a finished sale. The owner gives it one of two ways:
  - **At the counter:** the owner types their account password or passkey on the cashier's screen. Admins set a passkey on the User accounts page. Five wrong tries lock the check for 5 minutes.
  - **From anywhere:** the cashier taps "Send to the owner's phone". The request shows up wherever the owner is logged in, with Approve and Decline. The cashier's screen waits and updates by itself. A request nobody answers runs out after 15 minutes.
  - **Seeing requests:** they appear on the Dashboard and the Approvals page, with a count in the menu and the bell. The page beeps and the tab title changes when one comes in. "Notify me on this device" turns on phone or desktop notifications; this needs the app served over HTTPS. The page has to be open, though it can be in the background.
  - **Auto-approve** (the switch on the panel): when the owner is asleep or away, they turn on "Auto-approve". Cashiers' voids and returns then go through at once, with no password and no waiting. Turning it on also approves anything already waiting, after a confirmation. Each auto-approved one is marked "Auto-approved" in the history, and the panel shows how many went through in the last 24 hours, so the owner can check them when back. Turn it off to need the owner's OK again.
  - **The record:** every approval is kept on the Approvals page: who asked, who answered, how, and when. The sale and the return also show who approved them.
  - **Code:** `app/Services/Approvals.php` and `resources/js/components/ApprovalsPanel.jsx`.
- **Returns** (open a sale → Return items; on the Sales page, a cashier can open any receipt by its number): when a shopper brings something back, enter how many of each item came back, whether it can go back on the shelf, a reason, and how the money was given back (cash, GCash or card). The page shows the refund before saving.
  - **What changes:** the sale is edited down to what the shopper kept, so the sales reports, profit and best sellers count only what was really sold.
  - **The record:** each return is kept on the sale with a number (RT-…), the date and who did it, and it prints on the receipt.
  - **Promos:** free promo items come back first, so returning 1 of a Buy 1 Take 1 pair refunds nothing.
  - **Baskets:** they come back by the whole basket.
  - **Discounts:** a discount on the sale is shared out, so the refund is what was really paid.
  - **Stock:** items marked "back on the shelf" return to stock; damaged or expired ones stay out.
  - **Code:** `app/Services/SaleReturns.php`.
- **Users**: Owner/Admin sees everything. Cashier sees only the POS and their own sales, all in the POS's green with their own name at the top of the menu. Admin can void a sale (items go back to stock).

Stock leaves the earliest-expiring delivery first.

**Live updates:** the dashboard, products and sales pages are React screens that refresh themselves every 4 to 5 seconds
(`resources/js/useLive.js`). A sale on the cashier PC shows up on other devices without reloading, and changed stock
and new sales are briefly highlighted. Polling pauses while the browser tab is hidden.

**Phones and tablets:** below 1024px wide the menu slides in from the ☰ button, and the top bar keeps product search and alerts. On a phone, a table with 5 or more columns shows each row as a card with labels (`resources/js/tableCards.js` and "Tables on a phone" in `resources/css/app.css`); give a table `table-keep` to keep it a table, or `table-stack` to make it cards. Printed reports stay tables. On touch screens, buttons and fields are at least 40px tall and fields use 16px text, so phones don't zoom in when one is tapped.

**Private:** every page tells search engines not to list it (an `X-Robots-Tag: noindex` header from `app/Http/Middleware/NoIndex.php`, plus a robots meta tag), so the app only opens for people given the link. `public/robots.txt` leaves crawling open on purpose, so search engines can see that noindex.

**Years of data:** the sales, stock history and expiry queries have indexes made for them (`database/migrations/2026_11_11_000002_add_indexes_for_large_data.php`), and were timed against 400,000 sales and 1.4 million sale lines. Stock history pages with Previous / Next instead of counting every row. The dashboard's top sellers are kept for a minute and the cashier's best-seller order for 10 minutes, because both are asked for constantly. Any query slower than a second is written to `storage/logs/laravel.log` with its page, and so is a list that runs one query per row (tests fail on that).

## Installation

### 1. What the computer needs

| Program | Version | Where to get it |
|---|---|---|
| **XAMPP** (PHP and MySQL/MariaDB) | PHP 8.2 or newer | https://www.apachefriends.org |
| **Composer** (PHP packages) | 2.x | https://getcomposer.org/download |
| **Git** | any | https://git-scm.com |

Node.js is **not** needed to run the store: the screens come already built in `public/build`. It's only for changing them (see "Changing the screens" below).

On Windows, let the Composer installer use `C:\xampp\php\php.exe`. Open a new terminal afterwards and check that each one answers:

```bash
php -v
composer -V
git --version
```

### 2. Download the code and its packages

```bash
git clone https://github.com/maechael/cworkspos.git
cd cworkspos
composer install
```

### 3. Settings

```bash
copy .env.example .env        # Windows
# cp .env.example .env        # macOS / Linux
php artisan key:generate
```

`.env` already points at XAMPP's MySQL (user `root`, no password, database `arnold_bulan_minigrocery`). If your MySQL is set up differently, open `.env` in a text editor and change these lines:

```ini
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=arnold_bulan_minigrocery
DB_USERNAME=root
DB_PASSWORD=
```

### 4. Create the database and its tables

Start **MySQL** in the XAMPP Control Panel, then:

```bash
# Windows (XAMPP)
C:\xampp\mysql\bin\mysql -u root -e "CREATE DATABASE arnold_bulan_minigrocery CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
# macOS / Linux: mysql -u root -e "CREATE DATABASE arnold_bulan_minigrocery CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"

php artisan migrate --seed
```

You can also create the database in phpMyAdmin (http://localhost/phpmyadmin) instead of the `mysql` line.
`--seed` adds the two accounts below and the starting lists (categories, units, a walk-in supplier). There are no products or sales, so the store starts clean.

**Without `--seed` there are no accounts**, so every sign-in says "Wrong username or password". If you already ran plain `php artisan migrate`, add them with:

```bash
php artisan db:seed            # add --force if APP_ENV=production, or it stops to ask
```

Seeding again never changes a password that was already changed.

To try the app out with sample products, a delivery and a week of sales (not on the store's real copy):

```bash
php artisan db:seed --class=DemoSeeder
```

### 5. Start the app

```bash
php artisan serve
```

Open http://localhost:8000 and sign in.

### Signing in

| Role | Username |
|---|---|
| Owner / Admin | `arnold` |
| Cashier | `cashier` |

The starting passwords are in `database/seeders/DatabaseSeeder.php`. **Change both right after the first sign-in** (Owner: System → User accounts), because anyone who can read this code knows them.

#### Super admin (setup account, `cworks`)

**POS style** and **Scanner test** are for setting the store up, so only the super admin sees them. The owner does not. The super admin can do everything the owner can, and it is hidden from the owner's User accounts list so it can't be changed by mistake. There is only ever one super admin: the username `cworks`. Its password is never in the code. Put it in `.env` (which is not in git) before seeding:

```bash
SUPER_ADMIN_USERNAME=cworks
SUPER_ADMIN_PASSWORD="the password"
```

`php artisan db:seed` (or `migrate --seed`) then creates it. On a server that is already set up, run `php artisan user:super-admin`. Without a password in `.env` it asks for one. Making another account the super admin takes the flag off the old one. `php artisan user:super-admin cworks --remove` turns it back into a normal admin.

### Using it on phones and tablets in the store

Start the app so other devices on the same Wi-Fi can reach it, and find this computer's address:

```bash
php artisan serve --host=0.0.0.0 --port=8000
ipconfig                      # Windows: look for "IPv4 Address", such as 192.168.1.20
# ip addr                     # Linux / macOS: ifconfig
```

On the phone or tablet, open `http://192.168.1.20:8000` (with this computer's address). If Windows asks, allow PHP through the firewall on private networks.

### Running it with XAMPP's Apache instead

Put the folder in `C:\xampp\htdocs\`, start **Apache** and **MySQL** in the XAMPP Control Panel, and open `http://localhost/<folder name>/`, such as http://localhost/cworkspos/. The `.htaccess` in the folder forwards to `public/`. Set `APP_URL` in `.env` to the same address.

### Everyday commands

| What | Command |
|---|---|
| Start the app | `php artisan serve` |
| Run the tests (PowerShell; uses a throwaway in-memory database, never the store's) | `$env:DB_CONNECTION='sqlite'; $env:DB_DATABASE=':memory:'; php vendor/bin/phpunit --exclude-filter ExampleTest` |
| Run the tests (macOS / Linux) | `DB_CONNECTION=sqlite DB_DATABASE=:memory: php vendor/bin/phpunit --exclude-filter ExampleTest` |
| Clear cached settings after editing `.env` | `php artisan optimize:clear` |

### Getting a newer version later

```bash
git pull
composer install
php artisan migrate
```

### Changing the screens (developers only)

The screens (`resources/js`, `resources/css`) are built into `public/build`, and that build is committed so the store's computers don't need Node.js. After changing anything in `resources/js` or `resources/css`, install **Node.js 20 or newer** (https://nodejs.org) once, rebuild, and commit the new build with your change:

```bash
npm install                   # once, and again when package.json changes
npm run dev                   # optional: instant reload while working, in a second terminal beside php artisan serve
npm run build                 # before committing
git add -A
git commit -m "What changed"
git push
```

Stop `npm run dev` before testing the built version: while it runs, the app loads the screens from it instead of `public/build`.

### Importing products from the old POS

Owner: **System → Import from old POS** (or the button on Products). Choose the product list the old POS exports. It is an old Excel `.xls` file even when it is named `.csv`; `.xlsx` and real CSV work too. A preview shows what will happen, and nothing is saved until you press Import.

- Name, Price and Cost come over. Barcode 1 becomes the main barcode and Barcodes 2 and 3 extra ones. Qty becomes opening stock for new products, and Warn Qty the reorder level. Member prices, tax, colors and fonts are left behind.
- An exact duplicate row (same name and barcode) is skipped. A barcode the old POS gave to two different items stays on the first one only. A repeated name with another barcode becomes an extra barcode on the first.
- Items with no barcode get an in-store code you can print on a label.
- Products already here are matched by barcode, then by exact name. You choose whether to update their name, price, cost and reorder level, and separately whether to set their stock to the old Qty.

### Roles

| Role | Can use |
|---|---|
| Cashier | the cashier screen and their own sales |
| Cashier + Inventory | the cashier screen, plus products, receiving deliveries, stock counts, baskets, categories, units, suppliers and the stock reports. Not the dashboard, the sales report, approvals, accounts, imports or backups |
| Owner / Admin | everything except the super admin's setup pages |

Cashier + Inventory staff still need the owner's OK for voids and returns, like cashiers.

### Expiry dates on or off

Super admin: **POS style → Expiry dates**. It is **off** unless turned on. While off, nothing asks for or shows expiry dates: receiving, batch add, products, the dashboard, the bell and the expiry report. Dates already saved are kept and come back when it is turned on again.

### Reading receipts from a photo

On **Receive delivery**, **Photo of receipt** takes up to 5 photos (the pages of one receipt) and lists the items for checking. Nothing is saved until Receive is pressed. It is off until it has a key:

1. Sign in at https://platform.claude.com, add credit, and create an API key. Each receipt read uses a little of that credit. Setting a monthly spend limit there is a good idea.
2. Put the key in `.env`, never in the code (the repo is public): `ANTHROPIC_API_KEY=the key`
3. Run `php artisan migrate` once, then `php artisan optimize:clear`.

How it works:

- The photos go over the internet to Anthropic's Claude to be read. The store's products, prices and sales are not sent. The copies on this computer are deleted once read.
- Products are matched by what earlier deliveries taught it, then by a printed barcode, then by the closest name. A match by name is highlighted until someone says it is right. Each saved delivery teaches it that supplier's names, so later receipts need less checking.
- Receipts bill by the case, but stock is counted in pieces. The first time, it asks how many pieces are in a case and works out the quantity and cost per piece. It remembers the count for that supplier's next receipt.
- The receipt's total is shown beside the list's total, so a missing or misread line shows up.

### Backups

The whole database is backed up **every week** to `storage/app/private/backups` (gzipped `.sql`), and the newest 8 are kept. The owner sees them under **System → Backups**: download one, or press Back up now. `php artisan db:backup` makes one by hand.

- The backup is scheduled for Sunday 2 AM. That needs `php artisan schedule:run` every minute: a cron line on a Linux server, or a Windows Task Scheduler task.
- Without the scheduler, the first time anyone uses the app after the last backup turns a week old, the app makes one by itself, after the page has already loaded.
- Backups stay on the same computer, so download one now and then and keep it somewhere else. To restore, use phpMyAdmin → Import with the `.sql.gz` file.

### Emptying the store (keeps the accounts)

To remove the sample data, or start a copy over, keeping only the accounts:

```bash
php artisan store:clear
```

It lists what will go and asks you to type the database name before deleting anything.

**What is deleted:**
- every product and barcode
- every sale, receipt and return
- the approvals history
- every delivery, and the expiry dates they recorded
- baskets
- what receipts call each product
- stock counts
- stock history
- suppliers

**What is kept:**
- the accounts, with their passwords and passkeys
- the POS style settings

Categories and units go back to the starting lists. Numbering starts over, so the next sale or product is number 1.

This cannot be undone, so on the store's real copy, back up first:

```bash
C:\xampp\mysql\bin\mysqldump -u root arnold_bulan_minigrocery > backup-before-clear.sql
php artisan store:clear
```

On a staging copy, `php artisan store:clear --demo` empties it and adds fresh sample data. `--force` skips the question, for scripts.

### Before the store relies on it

- In `.env`, set `APP_ENV=production` and `APP_DEBUG=false`, so error pages don't show code and settings.
- Change the two starting passwords, as above.
- For big reports, give MySQL more memory: in `C:\xampp\mysql\bin\my.ini` set `innodb_buffer_pool_size=512M`, then stop and start MySQL in the XAMPP Control Panel.

## Barcode scanner

Any USB or wireless scanner in keyboard mode works with no driver. Sign in as the super admin, open **System → Scanner test** and scan an item to check it. That page doesn't change stock or record a sale.

On the cashier, receiving and stock count screens, a scan works wherever the cursor is:

- It's recognized by speed (`resources/js/useScanner.js`), so normal typing isn't affected. If the scanner test says a code came in slowly, keep the cursor in the scan box when scanning.
- Anything the scan typed into another field is undone. The invoice number on Receive delivery is the exception, so a printed invoice barcode can be scanned into it.
- On the payment screen or the kilo weight dialog, a scan is rejected with a low beep and doesn't change the amount or complete the sale.
- On the "Sale complete" screen, a scan starts the next customer's sale.

A 12-digit UPC and the same code as a 13-digit EAN with a leading zero count as the same product.
