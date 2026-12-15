# Site Failure Alerts for PrestaShop

The failures that cost the most make no noise. The shop opens, uptime is green — and no order has
come in since the payment module was updated, every order since lunch ended in "Payment error", or
order confirmations stopped reaching customers when the SMTP password changed.

Site Failure Alerts checks the shop at most every 15 minutes, after a page has been sent to a
visitor (or from a cron job, through its own URL with a secret token), and e-mails you when:

- **The shop stopped taking orders** — for the hours you choose (only for shops that actually sell:
  at least 3 orders in the last 30 days).
- **Paid orders are left waiting** to be shipped.
- **Orders end in "Payment error"** — a payment module may be broken.
- **The contact form went silent.**
- **E-mails are failing** — PrestaShop logged a failed send.
- **The home page is blank or not answering.**
- **A new SuperAdmin employee appears** — the classic sign of a break-in.

One e-mail when something goes wrong, one when it is back to normal. Open problems also show on the
back-office dashboard.

## Install

Modules → Upload a module → the zip. Then Configure: set the alert address and press
"Send a test e-mail".

## Privacy

Counts and dates only — never a customer name, address, amount or message. No call to any outside
service: the only request is to your own home page, and the only thing that leaves the shop is the
alert e-mail. Uninstalling removes all its settings.

## What it does not do

It watches one shop with fixed thresholds you choose. It does not learn what is normal for each
shop, rank problems across a portfolio, watch the server itself, or fix anything.

## Looking after many client shops?

[Agency Resource Keeper](https://www.ark-manager.com/) reads every site and server your agency looks
after against its own normal, and gives your team one prioritised list: what needs a person now,
what can wait, and what can be left alone.

PrestaShop 1.7.8 – 9 · PHP 7.2+ · AFL-3.0.

## Read more

- [Why we built it: thirty years of deciding what to fix first](https://www.ark-manager.com/why-we-built-it/)
- [PrestaShop orders stopped coming in: the shop is up, the sales are not](https://www.ark-manager.com/prestashop-orders-stopped/)
- [Free site failure alerts for every platform](https://www.ark-manager.com/free-site-failure-alerts/)
