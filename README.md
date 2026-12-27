# Enom registrar for FOSSBilling

Enom reseller adapter for [FOSSBilling](https://fossbilling.org). FOSSBilling does not ship an Enom adapter. This one registers, transfers, renews, and syncs domains through Enom's reseller API.

The reseller UID and API token are entered in the registrar form and stored by FOSSBilling. They are not in this repository. The tests replay recorded responses and do not call Enom.

Built and maintained by [TAJHOST](https://tajhost.com).

## Features

- Domain availability check (`Check`). Premium and EAP names are never reported as available and are never bought automatically.
- Registration (`Purchase`) using the client profile as the registrant contact.
- Inbound transfer (`TP_CreateOrder`) with the auth (EPP) code.
- Renewal (`Extend`).
- Expiry sync (`GetDomainInfo`). A registration date is written only when Enom returns one, which it currently does not — see "Known gaps".
- Nameserver updates (`ModifyNS`). Empty slots are omitted, and a request with no nameservers is refused.
- Registrar lock and unlock (`SetRegLock`, `GetRegLock`), kept in sync with the FOSSBilling locked flag.
- Contact updates for the registrant, admin and tech roles (`Contacts`, `GetContacts`), with the ICANN IRTP acknowledgement.
- Registrant (RAA) verification status and resend (`GetContacts`, `RAA_ResendNotification`).
- Transfer code by email (`SynchAuthInfo`): Enom sends the code to the registrant, so it is never shown in FOSSBilling or written to a log.
- WHOIS privacy (Enom ID Protect / WPPS) without Enom auto-renew.
- SSL certificate commands (Sectigo) for a separate SSL product module. They are not used by the registrar itself.
- Replies may be Enom's key=value text (including the `;URL Interface` preamble), XML or HTML. A JSON reply, a reply whose `ErrCount` is missing or not a non-negative integer, error text with `ErrCount=0`, and `Done` other than true are rejected. An Enom error is returned as the registrar error text, with the token and auth codes masked.

## Requirements

- FOSSBilling 0.8.9 or newer (tested on 0.8.9).
- PHP 8.3 or newer, which FOSSBilling 0.8.9 itself requires.
- An Enom reseller account, with the billing server's public IP allowed in Enom's API settings.

Upgrading from 1.0.0, 1.0.1 or 1.0.2: replace the single `Enom.php` file. The old sandbox checkbox is gone. Use FOSSBilling test mode. An Enom API token is recommended instead of the account password.

## Installation

Installation is manual. The extension installer in FOSSBilling 0.8.9 places modules, payment gateways, themes and translations only, so it cannot place a registrar file. Copy one file, then install the registrar from the admin panel.

### Copy the adapter, then install it

1. Copy `src/library/Registrar/Adapter/Enom.php` from this repository to `library/Registrar/Adapter/Enom.php` in the FOSSBilling installation (`src/library/Registrar/Adapter/Enom.php` if you run FOSSBilling from a source checkout). Keep a copy of the old file until you have tested.
2. In the admin panel, go to **System → Domain registration → Registrars → Enom → Install**.
3. Enter the reseller UID and API token. Use FOSSBilling's test mode when the account is an OTE account.

### From the release archive

Download `enom-1.0.14.zip` (or the latest `enom-<version>.zip`) from the [Releases](https://github.com/TAJ-IT-Solutions-Limited/fossbilling-enom/releases) page or from the FOSSBilling extensions directory. The archive contains `library/Registrar/Adapter/Enom.php`, `manifest.json` and `icon.svg`, with no wrapping folder. Copy `library/Registrar/Adapter/Enom.php` to the same path in your FOSSBilling installation, then go to **System → Domain registration → Registrars → Enom → Install**.

### Building the archive

`php bin/package.php` writes `dist/enom-<version>.zip`. The archive has no wrapping folder and no `src/` prefix. Copy `library/Registrar/Adapter/Enom.php` from the archive to `library/Registrar/Adapter/Enom.php` in a packaged FOSSBilling installation, or to `src/library/Registrar/Adapter/Enom.php` in a source checkout. Documentation is under `docs/`, so copying the adapter does not replace FOSSBilling's own README. `icon.svg` is a generic globe for the extensions directory. It is not Enom's logo, and it is not loaded by the registrar. The archive stays under 5 MiB. Then, in the admin panel, go to **System → Domain registration → Registrars → Enom → Install**.

## Configuration

Go to **System → Domain registration → Registrars → Enom**.

| Field | Description |
|---|---|
| Enom UID | Reseller account ID (the login username). Required. |
| Enom API token | The `pw` value from the Enom account. Required. It is not written to logs. Requests are sent as a POST body (verified against the live Enom API for `GetBalance`, `Check`, `GetDomainInfo` and a real `Extend`; the other write commands are covered by recorded-response tests. `docs/ote-checklist.md` lists the OTE run to do when test access is available), so the token is never in the URL. |
| EndUserIP for cron | Public IP sent as `EndUserIP` when a purchase or renewal runs from cron or the command line. |
| Premium contact URL | Optional. Shown to the client when a name is premium, for example `https://tajhost.com/contact`. Only an http or https address is used. |

FOSSBilling's **Enable Test Mode** sends commands to `https://resellertest.enom.com/interface.asp`. There is no separate sandbox checkbox.

In the Enom account, open the API settings and whitelist the public IP of the server that runs FOSSBilling. Enom checks that server IP. The visitor's address is sent separately as `EndUserIP` and does not replace the whitelist.

## For developers (repository only, not in the release zip)

### Read-only live check

`tools/live_readonly_check.php` lets you check an installation against the live Enom API without changing anything. It can send only `GetBalance`, `Check`, and `GetDomainInfo`. `Purchase`, `Extend`, `TP_CreateOrder`, and `ModifyNS` are refused before a request is made.

Put the UID and API token in the environment for that command. Do not pass them as arguments. Then clear the shell history:

```bash
ENOM_UID='the-uid' ENOM_TOKEN='the-token' php tools/live_readonly_check.php /path/to/fossbilling name.tld existing.name.tld
history -c
```

`name.tld` is a name to check for availability. `existing.name.tld` is a name already in the reseller account. The script loads the FOSSBilling installation before the adapter and does not load `config.php`. It prints `balance_ok`, `check`, `expiry`, `ns`, and `registered_at_kept`, never the balance amount or the token.

## Supported commands

| FOSSBilling action | Enom command | Result |
|---|---|---|
| Availability | `Check` | Available when `RRPCode` is 210, otherwise the `Available` flag. An available premium or EAP name raises the premium message instead |
| Transfer eligibility | `Check` | Eligible only when `RRPCode` is 211, or the `Available` flag is false |
| Register | `Check`, then `Purchase` | Registrant fields are taken from the client profile. A premium or EAP name, or a `Check` without `RRPCode` 210, stops before `Purchase`. Reserved in the paid-order record first |
| Transfer | `Check`, then `TP_CreateOrder` | Requires the auth (EPP) code. A premium name, or a `Check` without `RRPCode` 211, stops before `TP_CreateOrder`. Reserved in the paid-order record first |
| Retail pricing (read-only, used by Enom Tools) | `PE_GetRetailPricing` | `TLDOnly=1`, `Years=1`. Retail and cost of register, renew and transfer per TLD |
| Product cost (read-only, used by Enom Tools) | `PE_GetProductPrice` | Product type 10, 16 or 19 only |
| Renew | `GetDomainInfo`, then `Extend` | Uses the registration period on the order. The current expiry is read and stored first; without it `Extend` is not sent |
| Sync details | `GetDomainInfo` | XML reply. Expiry is read from `ExpiryDate`, or from `status > expiration`. Nameservers are read from `services/entry[name=dnsserver]/configuration/dns` and set on the domain object; FOSSBilling 0.8.x does not persist them yet (see "Known gaps"). |
| Nameservers | `ModifyNS` | Up to four nameservers; empty slots are omitted |
| Transfer code | `SynchAuthInfo` (1.0.10 and later), `GetAuthCode` as a fallback | Enom emails the code to the registrant; it is not returned to FOSSBilling or logged. When it cannot be sent, the client sees a contact-support message and error code `3004`. Staff see the details in the log |

## Known limitations

- **No premium sales.** Enom's `Check` flags (`IsPremiumName`, `IsEAP`, and `IsPremium` in version 2, see the [Check reference](https://api.enom.com/docs/check)) make the adapter refuse the name. The client sees "Premium domain — price on request. Contact us: <link>" with error code `3005`. FOSSBilling 0.8.9 passes that text through `__trans`, so an Arabic translation of the same string is used when the client language is Arabic and the locale has it. A registrar adapter cannot ship its own catalogue: FOSSBilling reads one gettext domain from `locale/<code>/LC_MESSAGES/messages.mo`. The Arabic entries are in `docs/locale/ar_SA.po` in the git repository. The install package does not include that file, because the module does not read it at runtime. Merge it into `locale/ar_SA/LC_MESSAGES/messages.po` on the install and compile `messages.mo`. Installing the package does not do this. The transfer check refuses a premium name the same way, registered or not, so FOSSBilling stops a premium transfer when it is ordered. `Purchase` and `TP_CreateOrder` are never sent for such a name. A `Check` reply without the flag is treated as not premium only when it carries a result code.
- **Contacts at registration come from the client profile.** Registration sends the registrant name, email, address, and phone from that profile. Later changes go through the contact update (1.0.7 and later).
- **ID Protect (WHOIS privacy):** Enom WPPS. FOSSBilling bills the renewals; the adapter **never** sets Enom auto-renew (`RenewName=0` on [PurchaseServices](https://api.enom.com/docs/purchaseservices), [SetRenew](https://api.enom.com/docs/SetRenew) `WPPSRenew=0` on disable/enable/renew). Before `SetRenew`, the adapter reads [GetRenew](https://api.enom.com/docs/GetRenew) (`RenewName`) and sends the same value as `RenewFlag` so the domain’s own auto-renew setting is unchanged when only `WPPSRenew` is updated. **Enable** (first customer payment): [GetWPPSInfo](https://api.enom.com/docs/get-wpps-info) → optional `PurchaseServices` + [EnableServices](https://api.enom.com/docs/enable-services). **Renew** (after FOSSBilling renewal paid): [RenewServices](https://api.enom.com/docs/renew-services) `Service=WPPS`. **Disable:** [DisableServices](https://api.enom.com/docs/disable-services). Status: `GetWPPSInfo` (`WPPSEnabled`, not ServiceSelect). TLD availability: `GetTLDDetails` `WPPSAvailable`;
- **Not implemented:** domain deletion.

## Known gaps

These are limitations of the FOSSBilling core or of Enom's API, not of the adapter. They are listed so nobody has to rediscover them in production.

| Gap | Why | Workaround |
|---|---|---|
| `registered_at` is cleared on every sync | `ServiceDomain\Service::syncWhois()` writes `formatRegistrarTimestamp($whois->getRegistrationTime())` unconditionally, and Enom's `GetDomainInfo` has no creation date, so the adapter returns `null` and the stored date is overwritten with `null`. | Proposed upstream fix only, in `docs/fossbilling-core-registered-at.patch`. It is for FOSSBilling maintainers. Do not apply it to a production billing install from this package. Reported upstream as [FOSSBilling#4656](https://github.com/FOSSBilling/FOSSBilling/issues/4656). Fixed upstream in FOSSBilling#4656; resolved in the first FOSSBilling release after 0.8.9. |
| Nameservers are not persisted from a sync | The adapter replaces `setNs1()`…`setNs4()` with Enom's set, clearing unused slots. A reply with fewer than two nameservers changes nothing. `syncWhois()` stores that object only in the serialized `details` column, and never writes the `ns1`…`ns4` columns. Delegation changes made in the Enom control panel therefore stay invisible in FOSSBilling. | Update nameservers from FOSSBilling, which writes both sides. A core change would be needed before a sync can store them. Reported upstream as [FOSSBilling#4656](https://github.com/FOSSBilling/FOSSBilling/issues/4656). Fixed upstream in FOSSBilling#4656; resolved in the first FOSSBilling release after 0.8.9. |
| `GetAuthCode` coverage | Enom exposes the auth code over the API for some accounts and TLDs only; the command is not in Enom's public command catalog. | The client sees a contact-support message and error code `3004`. Staff see the provider error and the panel or `SynchAuthInfo` hint in the log. |
| Write commands are not covered by the live check | `tools/live_readonly_check.php` refuses `Purchase`, `Extend`, `TP_CreateOrder` and `ModifyNS` by design, so those paths are only exercised against OTE. | Recorded-response tests in CI. Run `docs/ote-checklist.md` when OTE access is available. |

## Troubleshooting

The adapter returns Enom's `Err1` text as the registrar error.

- **Domain name not found.** `GetDomainInfo` was asked for a name that is not in this reseller account. Confirm the domain is registered under the same Enom UID configured in FOSSBilling.
- **Open order.** Enom already has a purchase or transfer order open for that name. Wait until the order completes, or cancel it in Enom, then retry. The adapter does not rewrite this message.
- **IP not whitelisted.** Enom rejected the call because the billing server's public IP is not in the account's API allow list. Add that IP in Enom's API settings. The request is sent by the FOSSBilling server, not by the visitor's browser.

### Paid orders that Enom did not confirm

`Purchase`, `Extend` and `TP_CreateOrder` are written to `enom-paid-pending.json` in the FOSSBilling data folder before they are sent. When Enom confirms the order, or refuses it with an error, the record is removed. When the outcome is unknown (a timeout or any other transport error, an HTTP error, or a reply that does not prove the order), the record stays and the admin sees:

> Enom did not confirm Purchase for example.com. It was not sent again and needs manual reconciliation in the Enom account.

The next attempt for the same domain does not send the command. It checks Enom instead (`GetDomainInfo` for a registration or renewal, `TP_GetDetailsByDomain` for a transfer) and removes the record only when the order is proven. Otherwise the admin sees "An earlier … is not confirmed", and the registrar log has the reason, the record key and the file path.

To reconcile by hand: look the domain up in the Enom account. If the order went through, finish the FOSSBilling order manually. If it did not, place it again only after you remove that record from the file (keep the rest of the file, and keep it valid JSON). A record older than 30 days is never reconciled automatically. If the file cannot be read or written, no paid command is sent until it is fixed.

### Renewals Enom carried out but FOSSBilling did not record

FOSSBilling 0.8.9 renews in steps:

1. `renewDomain`, which sends `Extend`.
2. `syncWhois`, which reads `GetDomainInfo` and stores the service.
3. The order's new expiry is saved.
4. The invoice item is marked executed.

A failure in steps 2 to 4 makes FOSSBilling run the whole task again: by cron up to 3 times, then again when an admin requeues the item. Before 1.0.6 the record was removed once Enom confirmed `Extend`, so that retry sent a second paid `Extend`. Enom's 24-hour renewal limit only shortens that window.

From 1.0.6 a confirmed renewal is kept as `remote_confirmed`, with:

- the Enom `OrderID`;
- the expiry before the renewal;
- the target expiry;
- when Enom confirmed it;
- which renewal it was: the domain, the expiry FOSSBilling held before the renewal (`expires_at`), and the years.

The next `renewDomain` for that domain then does one of three things:

- **The same renewal again.** FOSSBilling still holds the old expiry, because step 2 failed. `Extend` is not sent. The adapter checks with `GetDomainInfo` that Enom shows the renewed expiry, and reports success, so FOSSBilling can finish its steps. If Enom does not show it, the admin sees "An earlier Extend … is not confirmed".
- **The earlier renewal is recorded.** FOSSBilling holds the target expiry or later, and either the host has called `confirmRenewalRecorded()` or 30 days have passed since Enom confirmed. The record is removed and the new renewal is sent.
- **Anything else.** For example, FOSSBilling holds the new expiry but has not confirmed: step 3 or 4 failed, or a second payment arrived within 30 days. `Extend` is not sent, and the admin sees:

  > Enom already renewed example.com for an earlier payment, and FOSSBilling has not recorded that renewal as complete. Extend was not sent again and needs manual reconciliation of the invoice and the order.

  The registrar log has the Enom order, the target expiry, the expiry FOSSBilling holds, and the record. Check the invoice item and the order. If the renewal is complete in FOSSBilling, call `confirmRenewalRecorded()` or remove the record, then renew again.

**Host contract.** From the adapter, a retry of step 3 or 4 looks the same as next year's renewal, because FOSSBilling passes no invoice item id. So the adapter cannot tell them apart. The full fix needs FOSSBilling, or a module on the install, to call `Registrar_Adapter_Enom::confirmRenewalRecorded($domain)` after the renewal invoice item is marked executed. `$domain` is the `Registrar_Domain` from `Servicedomain::_getD()`, with the stored `expires_at`.

Without that call the adapter falls back to the 30-day rule. Two consequences:

- A second paid renewal of the same domain within 30 days stops for manual reconciliation.
- If an admin requeues a renewal item that failed at step 3 or 4 more than 30 days later, that renewal is sent again.

## Changelog

The full history, with every Enom command and test, is in [CHANGELOG.md](CHANGELOG.md).

### 1.0.14

- Package metadata only: the author link points to the TAJHOST FOSSBilling extensions page. The adapter code is the same as 1.0.13.

### 1.0.13

- Documentation and package metadata only: requirements are FOSSBilling 0.8.9 and PHP 8.3, the installation steps name the current archive, and this changelog is complete. The adapter code is the same as 1.0.12.

### 1.0.12

- SSL: the certificate is configured before the approver list is read, and an order can be recovered from Enom's certificate list.

### 1.0.11

- SSL certificate commands (Sectigo DV, OV, EV and wildcard) for a separate SSL product module: purchase, renew, CSR parsing, approver email, configuration, status and wholesale cost.

### 1.0.10

- The transfer code is requested with `SynchAuthInfo` and emailed to the registrant. It is never returned to FOSSBilling or logged.
- RAA verification status is shown with readable labels.

### 1.0.7 to 1.0.9

- Registrar lock and unlock, contact updates for the registrant, admin and tech roles with the ICANN IRTP acknowledgement, RAA verification resend, and an API token field (preferred) with the old password field as a fallback.
- Arabic messages for the new client-facing texts.

### 1.0.6

- A renewal Enom confirmed is kept until FOSSBilling records it, so a failure after `Extend` and the retry that follows never send a second paid `Extend`. New host method `confirmRenewalRecorded()`. See [Renewals Enom carried out but FOSSBilling did not record](#renewals-enom-carried-out-but-fossbilling-did-not-record).

### 1.0.5

- Premium and EAP names are refused at availability, and again just before `Purchase` or `TP_CreateOrder`. The paid command is not sent.
- New optional setting **Premium contact URL** for the client message.
- Read-only `getRetailPricing()` and `getProductCost()` for the Enom Tools module.
- New paid-order record: `Purchase`, `Extend` and `TP_CreateOrder` are reserved under a lock before they are sent, and an unconfirmed one is reconciled from Enom, never resent. No earlier release stored anything. See [Paid orders that Enom did not confirm](#paid-orders-that-enom-did-not-confirm).
- Stricter replies: a malformed `ErrCount`, an unknown `RRPCode`, a contradictory reply or a JSON reply is refused.
- The API token is a secret field, masked in `registrar_get`.
- Token and auth codes are masked in every log line and error.

Upgrade: replace the single `Enom.php` file, check that the FOSSBilling data folder is writable, then optionally fill **Premium contact URL** in the Enom registrar settings.

### 1.0.4

- A purchase with fewer than two nameservers sends `UseDNS=default` and no `NSx`, and logs the domain and the count.
- A delegation update with fewer than two nameservers is refused and makes no request.
- `GetAuthCode` failures are logged as warnings. The client still sees the contact-support message.
- Notes that FOSSBilling#4656 is fixed upstream for releases after 0.8.9. The 0.8.x workaround stays.

### 1.0.3

- Availability also reads Enom's indexed keys (`RRPCode1`, `Available1`).
- Nameserver requests omit empty slots; a request with no nameservers is refused.
- Transfers uppercase the registrant country.
- A refused `GetAuthCode` tells the client to contact support and returns error code `3004`. Staff see the details in the log.
- CI lints every PHP file and runs `composer validate`.
- A purchase with no nameservers sends `UseDNS=default`, because Enom requires `UseDNS` or `NSx`.
- Corrects two 1.0.2 notes (registration-date and nameserver persistence depend on FOSSBilling core, see Known gaps).

### 1.0.2 — Security and reliability update. All users should upgrade.

- Credentials are sent in the POST body, never in the URL.
- Replies that are not from Enom (no `ErrCount`) are rejected instead of treated as success.
- Purchase, renew, transfer and nameserver changes check Enom's `Done` and `RRPCode` (200/210/1300; 1300 is a queued registration).
- Transfers now work (correct `TP_CreateOrder` fields: `OrderType`, `DomainCount`, `SLD1`, `TLD1`, `AuthInfo1`).
- Registrations always send the client's full registrant details, so the reseller is never set as the owner. An empty state uses the client city; for AE, HK and QA an empty postal code is sent as `00000`.
- Nameserver and expiry-date sync fixed (no one-day shift; an empty registration date no longer clears a stored one).
- Supports Enom API tokens (recommended instead of the account password). The separate sandbox checkbox is gone; use FOSSBilling test mode.
- Compatible with the FOSSBilling 0.8.9 registrar contract (`getHttpClient()` signature).

Upgrade: replace the single `Enom.php` file.

### 1.0.1

- README aligned with the directory listing: installation, configuration, the command table, limitations, troubleshooting, and the company line below.
- Release archive placed `Enom.php` at `src/library/Registrar/Adapter/Enom.php`. From 1.0.4 the archive uses `library/Registrar/Adapter/Enom.php`.
- `manifest.json` uses type `domain-registrar` and sets `download_url` to this release.
- Adapter behavior is unchanged from 1.0.0.

### 1.0.0

- First public release of the adapter.

## About TAJHOST

[TAJHOST](https://tajhost.com) provides cPanel hosting, domain registration, SSL certificates and business email, together with IT infrastructure and security services. TAJHOST is a brand of TAJ IT Solutions Limited (registered in Malta, company no. C 117054). For questions or bug reports, open an issue or contact us through [tajhost.com](https://tajhost.com).

## License

Apache License 2.0. See [LICENSE](LICENSE).
