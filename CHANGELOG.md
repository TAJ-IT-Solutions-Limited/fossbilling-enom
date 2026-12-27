# Changelog

## 1.0.14

- Package metadata only: `author_url` points to the TAJHOST FOSSBilling extensions page. No adapter change.


## 1.0.13

- Documentation and package metadata only. Requirements: FOSSBilling 0.8.9 and PHP 8.3 (FOSSBilling 0.8.9 requires PHP 8.3). README installation names the current archive and the README changelog is complete. No adapter change.

## 1.0.12

- SSL wizard: `CertConfigureCert` before approver list; CSR approver parameters (`CertID`, contact fields); `sslContactParamsForConfigure()`; recovery without domain filter on [CertGetCerts](https://api.enom.com/docs/cert-get-certs).
- Adapter build: `2026-12-13-enom-1.0.12-ssl-csr-approver` (domain management + SSL through CU-EXT-0137).

## 1.0.11

- SSL certificate API (CL-EXT-0115 / CU-EXT-0121) for `Serviceenomssl` on Tajhost billing.
  - Purchase and renew via [PurchaseServices](https://api.enom.com/docs/purchaseservices) / [RenewServices](https://api.enom.com/docs/renew-services) with Sectigo (Comodo) SKUs.
  - Lifecycle: [CertGetCerts](https://api.enom.com/docs/cert-get-certs), [CertGetCertDetail](https://api.enom.com/docs/cert-get-cert-detail), [CertParseCSR](https://api.enom.com/docs/cert-parse-csr), [CertGetApproverEmail](https://api.enom.com/docs/cert-get-approver-email), [CertConfigureCert](https://api.enom.com/docs/cert-configure-cert), [CertPurchaseCert](https://api.enom.com/docs/cert-purchase-cert), [CertResendApproverEmail](https://api.enom.com/docs/cert-resend-approver-email), [CertReissueCert](https://api.enom.com/docs/cert-reissue-cert), [CertModifyOrder](https://api.enom.com/docs/cert-modify-order).
  - Wholesale cost via [PE_GetProductPrice](https://api.enom.com/docs/pe_getproductprice) product types 211/212/214/221.
  - Read-only `testSslApi()` for Enom Tools connection checks.
- Mocked tests in `tests/SslCertificateTest.php`.

## 1.0.10

- Live billing test fixes (CL-EXT-0111 / CU-EXT-0117).
  - Transfer code: use documented [SynchAuthInfo](https://api.enom.com/docs/synchauthinfo) with `EmailEPP=True` and `RunSynchAutoInfo=True`. The code is emailed to the registrant; it is never returned to FOSSBilling or logged.
  - RAA: map [GetContacts](https://api.enom.com/docs/getcontacts) `RAA_StatusDesc` and `RAA_Status` (`False` → verified, `True` → pending) to readable labels for the admin UI.

## 1.0.7

- Domain management (CL-EXT-0106 / CU-EXT-0112).
  - Registrar lock and unlock via [SetRegLock](https://api.enom.com/docs/SetRegLock); [GetRegLock](https://api.enom.com/docs/getreglock) during `getDomainDetails` keeps the FOSSBilling locked flag in sync with Enom.
  - Contact updates via [Contacts](https://api.enom.com/docs/contacts) and [GetContacts](https://api.enom.com/docs/getcontacts): registrant, admin, and tech roles; UAE/no-postcode placeholder; phone validation; ICANN IRTP acknowledgement gate and optional `IRTPOptOut`.
  - Transfer code: [GetAuthCode](https://api.enom.com/docs/GetAuthCode) is refused while the domain is locked (unlock first; no automatic unlock).
  - RAA: `readRegistrantVerificationStatus()` and `resendRegistrantVerification()` via [RAA_ResendNotification](https://api.enom.com/docs/raa_resendnotification).
  - Credentials: optional `api_token` field (preferred) with legacy `pw` fallback; sandbox already uses `resellertest.enom.com` when FOSSBilling test mode is on.
  - TLD extended-attribute audit in `docs/tld-ext-attributes-audit.md`.
- Arabic catalogue entries for new client-facing adapter messages.
- Mocked tests in `tests/DomainManagementTest.php`.

## 1.0.6

- Renewal lifecycle (review finding `fossbilling-enom-01`). Before, the paid-order record was removed as soon as Enom confirmed `Extend`. If `syncWhois`, storing the service, saving the order, or marking the invoice item executed then failed, FOSSBilling's retry sent a second paid `Extend`, including a retry by an admin requeue days later. Now:
  - A confirmed `Extend` stays in `enom-paid-pending.json` as `remote_confirmed`, with the Enom `OrderID`, the expiry before, the target expiry and the confirmation time.
  - The record names the renewal: the account, the mode, the domain, the expiry FOSSBilling held before it, and the years.
  - The same renewal again sends nothing, checks Enom, and reports success.
  - A renewal from the target expiry or later is sent only after `confirmRenewalRecorded()` or 30 days.
  - Anything else stops with "Enom already renewed … for an earlier payment" for manual reconciliation.
  - A transport error that Enom later proves done also becomes `remote_confirmed`.
  - An `Extend` that Enom refused is still cleared, so it can be paid again.
- New public method `confirmRenewalRecorded(Registrar_Domain $domain)`, the host contract for the step after the invoice item is executed. The README describes the integration and what happens without it.
- New Arabic entry in `docs/locale/ar_SA.po` for the new message.
- Diagnostics (`fossbilling-enom-02`).
  - An unexpected reply logs a body snippet only for `GetBalance`, `Check`, `PE_GetRetailPricing` and `PE_GetProductPrice`, which return no secrets. Every other command, including `GetAuthCode` and `GetDomainInfo`, logs its size and the reason only.
  - Redaction now also masks XML elements named like a secret (`AuthCode`, `EPPCode`, `AuthInfo`, `PW`, with or without a namespace, including CDATA).
  - An auth code that Enom returns is masked in every later log line of the session.
- `tools/live_readonly_check.php` (`fossbilling-enom-03`):
  - The empty config goes in a new randomly named 0700 folder, as a 0600 file that is created exclusively. Neither is reused if it already exists, and the write is checked.
  - Both are removed when the process ends.
  - Any failure stops the tool before `PATH_CONFIG` is set.
  - The old fixed path `enom-live-empty-config.php` in the shared temp folder is no longer used.
- Nameservers (`fossbilling-enom-04`). `getDomainDetails` replaces all four slots with Enom's set and clears the unused ones. A reply with fewer than two nameservers, or none, leaves the existing set.
- The package now includes `docs/locale/ar_SA.po` (`fossbilling-enom-05`). A test checks that it is in the package and that every entry keeps its placeholders.

## 1.0.5

- Premium names are never sold automatically. `Check` reads `IsPremiumName` and `IsEAP` (and `IsPremium` in a version 2 reply). An available premium or EAP name is not reported as available: the client sees "Premium domain — price on request. Contact us: <link>" with error code `3005`. Staff see the name and Enom's premium price in the log.
- Register and transfer run `Check` again just before `Purchase` or `TP_CreateOrder`. A premium or EAP name, a `Check` error, or a `Check` reply without a result code stops the order, and the paid command is not sent.
- The transfer check refuses a premium or EAP name with the same message, whether or not it is registered. FOSSBilling runs that check in `guest/servicedomain/can_be_transferred` and again when a transfer is ordered, so a premium transfer cannot be ordered or paid for. A `Check` reply without a result code is not transferable.
- Arabic entries for the three premium messages are in `docs/locale/ar_SA.po`, to merge into the install's `locale/ar_SA/LC_MESSAGES/messages.mo`.
- New registrar setting **Premium contact URL**. Only an http or https address is used. Without one, the message ends with "Please contact us."
- Two read-only methods for the Enom Tools module: `getRetailPricing()` (`PE_GetRetailPricing`, `TLDOnly=1`, `Years=1`, requires `Done=true`) and `getProductCost()` (`PE_GetProductPrice` for product types 10, 16 and 19 only). They send no write command.
- New: a paid-order record. No earlier release had one. `Purchase`, `Extend` and `TP_CreateOrder` are reserved in `enom-paid-pending.json` under `PATH_DATA` before they are sent. The record is written under an exclusive lock (`enom-paid-pending.json.lock`), to a temporary file that is then renamed over the old one, and every write is checked. If the record cannot be read, parsed or written, the paid command is not sent. The record key covers the Enom login, live or test mode, the command and the domain; the login is stored only as a hash, and the token is never stored.
- Every transport error on a paid command, a non-2xx status, and a reply that does not prove the order mean "outcome unknown": the record stays, the command is not sent again, and the admin sees "needs manual reconciliation". Only an explicit Enom refusal (`ErrCount` above 0) clears the reservation.
- An existing record is reconciled, never resent. A renewal is accepted only when `GetDomainInfo` shows the domain in this account with an expiry at least the requested years after the expiry read before the send; `renewDomain` reads that expiry first and sends nothing without it. A registration is accepted only when `GetDomainInfo` shows it registered, paid and owned by this login, with an expiry the ordered years after the reservation. A transfer is accepted only when `TP_GetDetailsByDomain` lists a non-zero order dated since the reservation with an open or completed status. An `OrderID` alone is never proof. A record older than 30 days is never reconciled automatically.
- A paid command counts as done only with `Done=true`, no unknown `RRPCode` (200 and 1300 are accepted), and `RRPCode` 200/1300 or a non-zero order id. `TP_CreateOrder` always needs a non-zero transfer order id. `210` is no longer accepted as a write result.
- Replies are stricter for every command: `ErrCount` must be a non-negative integer, error text with `ErrCount=0`, `Done` other than true, and an error count with a success code are refused. A JSON reply is refused; Enom documents text, HTML and XML only. Boolean values are also read correctly by the key lookups.
- `Check` before `Purchase` must return `RRPCode` 210 and before `TP_CreateOrder` 211 (or a readable `Available` flag). Any other code stops the order. The transfer check counts only 211 as transferable.
- The Enom API token setting is marked `secret`, so FOSSBilling 0.8.9 masks it in `registrar_get` and the admin form.
- The token, `password`, `AuthCode`, `EPPCode` and `AuthInfoN` values are masked by name in any case and position, and every value sent in the session is masked by value, in every log line and in Enom error text returned as an exception.
- Arabic entries for the five new paid-order messages are in `docs/locale/ar_SA.po`.

## 1.0.4

- Purchase, Extend, TP_CreateOrder, and ModifyNS fail closed unless Enom reports completion. A transfer order id still counts as completion when Done is omitted.
- A non-2xx HTTP status is a transport error and is not parsed as success.
- A timeout during Purchase or Extend looks the domain up with GetDomainInfo once and logs the OrderID. Nothing is stored: a later retry from FOSSBilling sends the paid command again. 1.0.5 replaces this with the paid-order record.
- **EndUserIP for cron** is required. Cron and command-line purchases and renewals send that address. A browser request uses the visitor IP. After upgrading, fill that field in the Enom registrar settings, or cron renewals fail.
- A purchase with fewer than two nameservers sends `UseDNS=default`. A delegation update with fewer than two nameservers is refused.
- `php bin/package.php` builds `enom-<version>.zip` for the extensions directory: `library/Registrar/Adapter/Enom.php` at the archive root, documentation under `docs/`, and a generic `icon.svg`. There is no `src/` prefix and no wrapping folder. Directory entries are mode `0755` and files are mode `0644`.
- `GetAuthCode` failures are logged as warnings. The client still sees the contact-support message.
- Notes that FOSSBilling#4656 is fixed upstream for releases after 0.8.9. The 0.8.x workaround stays.

## 1.0.3

- Availability: reads Enom's indexed keys (`RRPCode1`, `Available1`) as well as the plain ones, so an account that always indexes cannot make every name look taken.
- Nameservers: empty slots are no longer sent (`NS3=` / `NS4=`); `modifyNs` refuses a request that has no nameservers at all, so an empty delegation can never reach the registry.
- Transfers: the registrant country is uppercased, matching the registration path.
- Auth code: when the code cannot be retrieved, the client sees a contact-support message and error code `3004`. Staff see the provider error and the panel or `SynchAuthInfo` hint in the log.
- CI: lint every PHP file and run `composer validate`, in addition to PHPUnit.
- A purchase with no nameservers sends `UseDNS=default`, because Enom requires `UseDNS` or `NSx`.
- Corrects two 1.0.2 notes (registration-date and nameserver persistence depend on FOSSBilling core, see Known gaps).

## 1.0.2 — Security and reliability update. All users should upgrade.

- Credentials are sent in the POST body, never in the URL.
- Replies that are not from Enom (no `ErrCount`) are rejected instead of treated as success.
- Purchase, renew, transfer and nameserver changes check Enom's `Done` and `RRPCode` (200/210/1300; 1300 is a queued registration).
- Transfers now work (correct `TP_CreateOrder` fields: `OrderType`, `DomainCount`, `SLD1`, `TLD1`, `AuthInfo1`).
- Registrations always send the client's full registrant details, so the reseller is never set as the owner. An empty state uses the client city; for AE, HK and QA an empty postal code is sent as `00000`.
- Nameserver and expiry-date sync fixed (no one-day shift; an empty registration date no longer clears a stored one).
- Supports Enom API tokens (recommended instead of the account password). The separate sandbox checkbox is gone; use FOSSBilling test mode.
- Compatible with the FOSSBilling 0.8.9 registrar contract (`getHttpClient()` signature).

Upgrade: replace the single `Enom.php` file.

## 1.0.1

- First packaged registrar adapter.
