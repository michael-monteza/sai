# Sub-processors and third-party services

To be completed by the operator for each deployment. Argus itself has no built-in sub-processors; what applies depends on how it is hosted and configured.

| Service | Purpose | Data involved | When it applies |
|---|---|---|---|
| Hosting provider [name, country] | Servers and database | All customer data | Always (or customer-hosted: none) |
| Backup storage [name] | Backups | All customer data | If used |
| jsDelivr, cdnjs, Google Fonts | Browser libraries and fonts | The user's IP address and browser details, sent by their browser | Always, unless libraries are self-hosted |
| Google (sign-in) | Optional single sign-in | User email and name | Only if the company enables Google sign-in |
| Customer's SIEM or webhook | Event streaming | Audit and usage events | Only integrations the customer sets up |

Operators who must avoid CDN use should self-host the browser libraries (not yet packaged).
