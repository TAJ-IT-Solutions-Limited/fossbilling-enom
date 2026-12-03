# Enom reply shapes from the API reference

These files are copied from the examples in Enom's public API reference. They are not OTE recordings. Replace them with recorded OTE replies, without the UID or token, when OTE access is available (`docs/ote-checklist.md`).

| File | Source |
|---|---|
| `check-free.txt` | [Check](https://api.enom.com/docs/check), version 1 fields `RRPCode` and `IsPremiumName` |
| `check-taken.xml` | [Check](https://api.enom.com/docs/check), version 1 example (`RRPCode` 211) |
| `check-premium.xml` | [Check](https://api.enom.com/docs/check), "Premium" example (`IsPremiumName`, `PremiumPrice`) |
| `check-eap.xml` | [Check](https://api.enom.com/docs/check), "EAP" example (`IsEAP`) |
| `check-v2-premium.xml` | [Check](https://api.enom.com/docs/check), version 2 example (`Domains > Domain > IsPremium`), shortened |
| `pe_getretailpricing.txt` | [PE_GetRetailPricing](https://api.enom.com/docs/pe_getretailpricing), `key=value` text example, the `.` lines removed |
| `pe_getretailpricing-colon.txt` | [PE_GetRetailPricing](https://api.enom.com/docs/pe_getretailpricing), `key: value` text example, the `.` lines removed |
| `pe_getproductprice.txt` | [PE_GetProductPrice](https://api.enom.com/docs/pe_getproductprice), text example |
| `getdomaininfo.xml` | [GetDomainInfo](https://api.enom.com/docs/getdomaininfo), XML example, the `services` block shortened to the name servers |
| `tp_getdetailsbydomain.txt` | [TP_GetDetailsByDomain](https://api.enom.com/docs/tp_getdetailsbydomain), text example, the first two orders kept and `ordercount` set to 2 |

The `TrackingKey` values and the `party-id` are replaced with a zero GUID so the secret scan stays clean. Tests replace the `expiration`, `belongs-to` and order values where a case needs other dates or another account.

`check-free.txt` has no direct example in the reference. It uses the version 1 field names listed there, with the values a free, non-premium name returns.
