# TLD extended attributes audit (GetExtAttributes)

Enom requires **ExtendedAttributes** on some TLDs at registration or contact change. Taj Host must either collect them at checkout or mark the TLD unsellable until supported.

## How to verify

Run [GetExtAttributes](https://api.enom.com/docs/getextattributes) per TLD on the Enom OTE account before enabling sales. This document lists TLDs commonly sold at Taj Host that typically need extra fields (verify against OTE; registry rules change).

## TLDs that need extended attributes (proposed: collect at checkout)

| TLD | Typical Enom / registry fields | Proposal |
| --- | --- | --- |
| `.us` | Nexus category / purpose (`us_nexus`, `us_purpose`) | Collect on storefront + pass at register/transfer; block cart until present |
| `.ca` | CIRA legal type, agreement flags | Collect + legal agreement checkbox |
| `.eu` | Registrant language / citizenship (varies) | Collect registrant EU eligibility attestation |
| `.uk` | Nominet terms (registrar flow) | Use Enom defaults where allowed; otherwise legal-type picker |
| `.de` | DENIC contact / NS constraints | Verify GetExtAttributes; often NS and admin rules |
| `.fr` | AFNIC legal entity fields | Entity type + SIREN/SIRET where applicable |
| `.it` | Registrant entity type, tax IDs | Collect entity type + fiscal code for companies |
| `.es` | Legal form / ID types | Collect identificación fields |
| `.au` | Eligibility type + policy IDs | Eligibility picker + ID |
| `.nz` | Registrant extra details | Per GetExtAttributes output |
| `.pro` | Profession | Profession field |
| `.travel` | Travel industry UIN | UIN or mark unsellable |
| `.jobs` | Company website + industry | Website URL validation |

## TLDs sold via AEserver registry (ID Protect N/A; extended attrs separate)

`.ae`, `.co.ae`, `.net.ae`, `.bh`, `.qa`, `.abudhabi` — confirm with AEserver/Enom whether Enom is used; if not, this adapter does not apply.

## TLDs usually without extra storefront fields (still run GetExtAttributes once)

`.com`, `.net`, `.org`, `.info`, `.biz`, `.xyz`, `.online`, `.site`, `.store`, `.tech` — empty or minimal GetExtAttributes on standard reseller accounts; **do not assume**; log and fail closed if Enom returns required attrs missing at purchase.

## Operational rule

1. New TLD enabled in FOSSBilling → run GetExtAttributes in OTE, file result in this doc.
2. If required attrs are non-empty and checkout does not collect them → set TLD `allow_register=0` until implemented.
3. Never swallow Enom `ErrX` about extended attributes; surface the message to admin and client.