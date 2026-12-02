<h1>Description</h1><br>
PayPal Express Checkout is a secured and easy way to start getting paid.<br><br><strong>With Express Checkout merchants can</strong>:
<br>
<ul><li>Increase sales</li><li>Get new customers. Leverage the growing network of millions of PayPal accounts</li><li>Own the entire customer relationship. Customers return to your site to confirm payment</li></ul>

<br><strong>With Express Checkout customers can</strong>:
<br>
<ul><li>Speed through checkout with as few as 3 clicks with information protected securely with PayPal</li><li>Make payments using their credit card, debit card, bank account, PayPal balance, or an e-check</li><li>Bring you repeat, loyal business because they love the simple checkout experience.</li></ul>

<br>When customers complete a purchase, they return to your site so you can cross-sell, upsell, and gather direct-marketing data.

<h1>Installation</h1><br>
Need to have long install instructions and maybe links to the kb articles

<h2>Webhook for pending payments</h2><br>
PayPal sometimes holds a payment as pending, for example while it is under review. Clientexec marks the invoice pending and doesn't charge it again.
When PayPal finishes the payment, a webhook marks the invoice paid (or declined).
The plugin registers this webhook in your PayPal REST app by itself, the first time a client links PayPal and whenever a payment is pending. It points to the Callback URL shown on this plugin's settings page (.../plugins/gateways/paypalvault/callback.php) with the events Payment capture completed, denied and declined.
PayPal only accepts HTTPS webhook URLs, so this needs your Clientexec URL to use HTTPS. If the webhook can't be created, the reason is logged in the Event List and an admin has to mark pending invoices paid by hand.
