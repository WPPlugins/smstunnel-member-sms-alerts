=== SMSTunnel Member SMS Alerts ===
Contributors: narcisbodea, nicunarcisbodea
Tags: sms, wp-members, membership, user registration, notifications
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Text WP-Members members when they register or their account is approved, and yourself when someone registers. App on Google Play.

== Description ==

**[Get the SMSTunnel app on Google Play](https://play.google.com/store/apps/details?id=io.smstunnel.app)**

SMSTunnel Member SMS Alerts is an add-on for the WP-Members plugin. It texts your members when they register, when you approve their account and when their membership is set, and texts you when someone registers, using your own Android phone and your own SIM card, through the SMSTunnel service.

The texts are sent from your own Android phone and number. You link the phone to your site by QR code in the main SMSTunnel plugin, and you can remove that connection anytime from the SMSTunnel app.

**End-to-end encryption.** Turn it on in the SMSTunnel plugin and these texts are encrypted for your phone before they leave WordPress, so only your phone can read the words. After your phone sends it, a text travels over the mobile network like any other SMS.

This is a third-party integration built by SMSTunnel.io. It is not affiliated with, endorsed by, or sponsored by WP-Members or its trademark owner.

**Texts to the member** (each one off until you turn it on, each with its own message):

* Registered: someone registered on the WP-Members registration form and can use the account at once
* Waiting for approval: someone registered while "Moderate registration" is on in WP-Members
* Account approved: you activated the account, or activated it again after it was deactivated
* Deactivated: you deactivated an account that was active
* Membership set: a membership was given to the member or renewed, with the date it is valid until when it has one

**Texts to you**, on up to 3 numbers: a new member registered, or someone registered and waits for your approval.

Every text goes to one member about their own account, or to your own numbers. There is no way to send one message to many members.

You choose the WP-Members field that holds the member's mobile number: its Phone field, or any text field of your own. Members without a number that can be texted are skipped, and the settings screen lists the last texts with the reason when one was not sent.

**Placeholders:** {first_name}, {display_name}, {username}, {site_name}, {login_url}, {profile_url}, {membership}, {valid_until} in texts to members; {display_name}, {username}, {email}, {site_name}, {edit_url}, {review_url} in texts to you.

**Requirements:**

* WordPress 6.2 or higher
* PHP 7.4 or higher
* WP-Members 3.5 or higher
* SMSTunnel plugin (for sending SMS)

== Installation ==

1. Install and activate the SMSTunnel plugin, install the SMSTunnel app on your Android phone from Google Play (https://play.google.com/store/apps/details?id=io.smstunnel.app), and pair the phone.
2. Install and activate WP-Members, and keep a phone field (such as its Phone field) on your registration form.
3. Upload the plugin files to the `/wp-content/plugins/smstunnel-member-sms-alerts` directory, or install the plugin through the WordPress plugins screen directly, and activate it.
4. Go to SMSTunnel > SMS for WP-Members, choose the phone field and turn on the texts you want.

== Frequently Asked Questions ==

= Do I need the SMSTunnel plugin? =

Yes. This add-on sends messages through the main SMSTunnel plugin, which handles the connection to your paired phone. Nothing is sent until the SMSTunnel plugin is linked to your phone.

= Which phone numbers get a text? =

Numbers written with their country code, starting with + or 00, such as +40712345678. WP-Members saves a phone field as the member types it, and a number written without the country code does not say which country it belongs to, so it is skipped rather than guessed. Ask for that format in the field's label. Premium-rate numbers are always skipped.

= Which registrations count? =

Registrations made on the WP-Members registration form, the same ones WP-Members sends its own e-mails for. Users you add in wp-admin, and users who register on WordPress's own form or on another plugin's form, do not trigger the registration texts. The texts have their own switches: they do not depend on WP-Members' "Notify admin" setting or on its e-mails.

= Is there a text when a membership expires? =

No. WP-Members checks whether a membership is still valid when the member opens restricted content; it does not announce the moment a membership expires, so there is nothing reliable to send a text on. The "Membership set" text can tell the member the date the membership is valid until.

= Can a member get the same text twice? =

No. A registration is texted once. An approval or a deactivation gives a text only when the account really changes (an account that is already active is not approved again). Each text also carries a key that the SMSTunnel service uses to send it only once, even if WordPress repeats the request. A text that cannot be sent is not tried again. Being deactivated and later activated again is a new change and gets its own text.

= What happens when I change many members at once? =

When one action changes more than 10 members (several users selected together on the Users screen, an import), none of them gets a text, and the list of last texts says so. Change members one by one, or a few at a time, for them to get their texts.

= Can someone use the registration form to text strangers? =

Texts caused by visitors (registrations) have limits: a number gets texts for only one member in 24 hours, and at most 20 members an hour are texted. You can also turn on a CAPTCHA for the registration form in WP-Members.

= Does it work with the SMSTunnel E-mail texts? =

Yes, they are separate. If WP-Members' "Notify admin" e-mail is on and you made an E-mail texts rule that covers it, and you also turn on a text to you here, a registration gives you both texts; turn one of them off if you want only one.

= What does the add-on keep? =

Your settings, a list of the last 30 texts (when, which member, the number shortened, and the outcome; never the words), and, on each member's account, how many texts of each kind were handed to SMSTunnel. For texts caused by visitors, the numbers of the last 24 hours are kept as a keyed hash, to apply the limits above. Uninstalling the add-on removes all of it.

== External Services ==

This plugin relies on the SMSTunnel service to deliver SMS notifications. When a text is due, the main SMSTunnel plugin sends the request to the SMSTunnel API with your SMSTunnel API key, and the service forwards the text to your own paired Android device for delivery.

This service is provided by SMSTunnel.io (NARBOWEB SRL):

* **Service**: SMSTunnel.io (NARBOWEB SRL)
* **Service URL**: https://smstunnel.io
* **When data is sent**: Only when someone registers on the WP-Members form, or you activate or deactivate a member's account or set a membership, and you have turned on the text for that moment.
* **Data sent**: The recipient phone number, the SMS message content (with the member details you include in the message), and a request key made of a hash of your site address, the member's user ID and a counter, so the service sends each text only once.
* **Privacy Policy**: https://smstunnel.io/privacy
* **Terms of Service**: https://smstunnel.io/terms

This plugin is a third-party integration and is not affiliated with, endorsed by, or sponsored by WP-Members or its trademark owner. "WP-Members" is a trademark of its owner.

== Changelog ==

= 1.0.0 =
* Initial release
