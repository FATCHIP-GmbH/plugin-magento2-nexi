# Changelog - nexi Paygate for Magento 2

### Unreleased
* Improved validation of returns and notifications, a configured HMAC key is now required
* HMAC key and encryption password are now stored encrypted, existing values are converted by setup:upgrade
* Added test mode option for Przelewy24 direct mode (default: off), test systems have to enable it
* Added order comment when a payment is received for a canceled order
* Removed unused route nexi/onepage/notify
* Improved output escaping in templates
* Prevented multiple submits of the order review page, a repeated submit now leads to the success page
* Fixed Ratepay orders without tax, the VAT information is now only sent for orders with tax
* Fixed Ratepay basket amount for discounts that are applied on prices excluding tax
* After the update setup:upgrade and setup:di:compile are required

### 1.0.6
Released 2026-08-05
* Changed order handling with browser back/forward buttons

### 1.0.5
Released 2026-07-09
* Added PayPal Express default shipping cost config

### 1.0.4
Released 2026-06-18
* Added compatibility to Magento 2.4.9 and PHP 8.5

### 1.0.3
Released 2026-05-08
* Implemented DeviceToken mechanic for Ratepay payment methods
* Changed success status detection
* Fixed problem with creditcard silent mode

### 1.0.2
Released 2026-03-12
* security hardening
* Added pre- and suffix to transID

### 1.0.1
Released 2026-02-25
* Added Wero payment method
* Added default config values
* Fixed session problem with race condition in checkout

### 1.0.0
Released 2025-11-03
* Initial Release
