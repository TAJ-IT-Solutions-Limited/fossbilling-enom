# Changelog

## 1.0.5

- Premium names are never sold automatically. `Check` reads `IsPremiumName` and `IsEAP` (and `IsPremium` in a version 2 reply). An available premium or EAP name is not reported as available: the client sees "Premium domain — price on request. Contact us: <link>" with error code `3005`. Staff see the name and Enom's premium price in the log.
- Register and transfer run `Check` again just before `Purchase` or `TP_CreateOrder`. A premium or EAP name, a `Check` error, or a `Check` reply without a result code stops the order, and the paid command is not sent.
- The transfer check refuses a premium or EAP name with the same message, whether or not it is registered. FOSSBilling runs that check in `guest/servicedomain/can_be_transferred` and again when a transfer is ordered, so a premium transfer cannot be ordered or paid for. A `Check` reply without a result code is not transferable.
- Arabic entries for the three premium messages are in `docs/locale/ar_SA.po`, to merge into the install's `locale/ar_SA/LC_MESSAGES/messages.mo`.
- New registrar setting **Premium contact URL**. Only an http or https address is used. Without one, the message ends with "Please contact us."
- Two read-only methods for the Enom Tools module: `getRetailPricing()` (`PE_GetRetailPricing`, `TLDOnly=1`, `Years=1`, requires `Done=true`) and `getProductCost()` (`PE_GetProductPrice` for product types 10, 16 and 19 only). They send no write command.
- Keeps the 1.0.4 timed-out Purchase or Extend marker: a retry still reads `GetDomainInfo` and does not send the paid command again.

## 1.0.4

- Purchase, Extend, TP_CreateOrder, and ModifyNS fail closed unless Enom reports completion. A transfer order id still counts as completion when Done is omitted.
- A non-2xx HTTP status is a transport error and is not parsed as success.
- A timeout during Purchase or Extend looks the domain up with GetDomainInfo once and logs the OrderID. The paid command is not sent again.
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
