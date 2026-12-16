# Pinelabs Magento Plugin for V3 api's

# How to install

 ### Manual Install

```sh
    # goto root folder of your magento installation
    cd app/code
    wget {{ extension url }}
    tar -xf {{ Extension file }}

    # cd back into root folder
    php bin/magento module:enable Pinelabs_PinePGGateway
    php bin/magento setup:upgrade
    php bin/magento setup:di:compile
    php bin/magento setup:static-content:deploy -f
```

# Supported Magento Version

 - 2.3.4 , 2.4.2 , 2.4.7 , 2.4.9


# Updated Features 

- Click link to check all api use in this plugin  [read more](https://developer.pinelabsonline.com/reference/orders-create) .

 - Pinelabs Online [read more](https://developer.pinelabsonline.com/reference/orders-create) integration to magento 2.
 
# How To Configure

 1. Login Into Admin Panel.
 2. Go to Stores Configuration.
 3. Go to payment Methods Tab inside Sales Section.
 4. Scroll down and locate Pinelabs Online.
 5. Fill your details Merchant Id, Merchant Secret, Merchant Access Code.

Select **Checkout Provider**: IPG (the default) or Credit+ PO. For Credit+ PO,
configure the environment, token username, API key and transaction X-username
for the order's store view. Test mode uses the Credit+ PO UAT discovery host;
live mode follows the WooCommerce integration's merchant lookup and supports
WIO and ENBD bank hosts. Confirm the live discovery host with the provider
before production use.

Credit+ PO returns are verified using the transaction enquiry API. Only a
CAPTURED or PROCESSED status is recorded as a captured payment; AUTHORIZED is
recorded as an authorization without an invoice or capture. Other statuses
remain unconfirmed and require reconciliation. Credit+ PO refunds are initiated
through Magento credit memos, using the original transaction's provider and
gateway host. Like the WooCommerce integration, an accepted REFUND_INITIATED
response records a Magento refund before the gateway's final settlement; check
the provider's refund status separately. Do not use the direct IPG refund
action for Credit+ PO orders.

Set Magento's **Secure Base URL** to the public HTTPS storefront URL for each
deployed store view. PinePG uses the order's store view to build the browser
return URL. The callback must accept a direct HTTPS POST; an HTTP-to-HTTPS
302 can drop the payment result fields. This setting applies to newly created
PinePG orders, not orders that already have a callback URL.

# Support / Help


## 🔔 Webhook Configuration (PinePG)

The PinePG Magento plugin supports secure webhook handling for real-time payment status updates.

### Webhook URL
Configure the following webhook URL in the PinePG dashboard:

https://merchanturl.com/pinepg/standard/webhook



> 🔹 Replace `merchanturl.com` with your actual merchant domain.

### Features
- Supports PinePG V3 webhooks
- HMAC SHA256 signature verification (Svix format)
- Replay attack protection using timestamp validation
- Handles payment success and failure events securely

### Notes
- The webhook endpoint accepts **POST** requests only
- Ensure the webhook secret is correctly configured in Magento admin
- The endpoint is CSRF-exempt by design for external callbacks