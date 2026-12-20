# Bookly security maintenance

Baseline reviewed 2026-12-20. The shop owner assigns the business, engineering and operations roles below. Review this document whenever a provider, role, payment flow or data category changes. Keep approvals, account identifiers and incident evidence in a restricted register outside this repository.

## Data flows and trust boundaries

```mermaid
flowchart LR
    Browser[Customer browser] -->|Orders and account data| API[Laravel API]
    Staff[Staff browser] -->|Staff session and approved operations| API
    Browser -->|Static application| Vercel[Vercel]
    Staff -->|Static application| Vercel
    Telegram[Telegram] -->|Shop and support updates| API
    API -->|Order updates and support replies| Telegram
    API -->|Identity confirmation| Identity[Enabled sign-in and bot-check providers]
    API -->|Transaction status query| Bank[Bakong or configured relay]
    Bank -->|Payment evidence| API
    API <-->|Accounts, orders, ledgers and access records| DB[(PostgreSQL)]
    API <-->|Covers and reader assets| Files[Configured storage]
    API -->|Messages| Mail[Mail provider]
    API -->|Operational events| Monitor[Monitoring and alerts]
    API -->|Optional search or assistant requests| Model[Configured model provider]
    DB -->|Nightly database dump| Runner[Backup runner]
    Runner -->|Encrypted artifact| Vault[Restricted artifact storage]
```

The frontend delivers the user interface. The API decides identity, permissions, totals, inventory and access to books. Treat the two browsers, messaging platform, payment provider and hosting accounts as separate trust boundaries. Background jobs must preserve the same business rules as foreground requests. Database backups and object storage have independent recovery paths.

## Protection goals and evidence

| Business risk | Required control | Owner and evidence |
| --- | --- | --- |
| An unattended workstation retains staff access | Enforce session age, inactivity, two-factor enrollment and revocation on the server | Access owner checks StaffAuthTest and the staff login history |
| A delayed receipt leads to duplicate fulfilment or a second refund | Confirm the payment row and reconcile alternate receipts separately | Finance owner signs the [daily close](FINANCIAL_CONTROLS.md) and references the settlement record |
| Support or analytics data outlives its purpose | Limit recipients, minimize message content and verify cleanup completion | Support lead records retention counts and outstanding holds |
| A physical return incorrectly removes ebook access | Recalculate ownership from the customer, format and order state | Catalogue lead checks EbookReaderTest and StaffReturnsTest |
| A service outage interrupts recovery or order handling | Test isolated restores and reconcile orders before reopening | Operations owner records recovery time, restored business date and discrepancies |
| A provider or staff assignment changes | Review current grants against the matrix below and remove unused access | Owner records approval, change date and next review |

These are operating requirements. Automated checks cover application behavior. They do not certify deployed settings, provider permissions or regulatory compliance.

## Staff permission matrix

All protected business routes require authenticated staff and enabled two-factor authentication. The API applies the route checks in [routes/api.php](../routes/api.php). The [staff model](../app/Models/StaffUser.php) supplies default abilities. Customers cannot gain staff privileges through a customer session.

| Ability | Standard staff | Administrator | Representative scope |
| --- | --- | --- | --- |
| `catalog:view` | Assignable | Yes | View stock, stock history and ebook metadata |
| `catalog:manage` | Assignable | Yes | Restock, edit listings and replace reader files |
| `orders:view` | Assignable | Yes | View orders, returns and order documents |
| `orders:manage` | Assignable | Yes | Change status, confirm payment and process returns |
| `customers:view` | Assignable | Yes | View customer profiles and notes |
| `customers:manage` | Assignable | Yes | Manage tags and notes, reset reader devices |
| `reviews:manage` | Assignable | Yes | Moderate reviews and ratings |
| `support:manage` | Assignable | Yes | Handle support conversations and support knowledge |
| `reports:view` | No | Yes | Administrator reports |
| `members:manage` | No | Yes | Staff invites, role changes and recovery |
| `settings:manage` | No | Yes | Administrator settings, including payment settings |
| `newsletter:manage` | No | Yes | Campaign management and sending |

A null permission list gives staff the eight assignable defaults. An explicit empty list gives none of those eight. Specify read and manage permissions separately. Administrator routes check the admin role ability. Granting a label alone does not grant that role. Exports, customer suspension and permanent administrative decisions require the applicable administrator route. Review the [session and recovery guide](ACCOUNT_SECURITY.md) before changing membership.

## Customer information lifecycle

| Category | Application behavior | Review action |
| --- | --- | --- |
| Unfinished registrations | Hourly cleanup, default age 48 hours | Verify the configured threshold and successful pruning |
| Closed accounts | Sessions end at closure. The default reopening period is 30 days, then daily erasure removes profile details and addresses. Orders remain. | Check the actual cutoff and record outstanding legal holds before changing policy |
| Closed support conversations | After one year, the daily task removes message content, identifying links and comments | Verify the anonymization timestamp and separately check external mail and chat copies |
| Inactive search terms | Pruned after 180 days without a search | Check a sample period using aggregate counts |
| Expired API tokens and failed jobs | Expiry is enforced immediately. Token cleanup has a 24-hour grace period. Failed jobs are retained for seven days. | Confirm maintenance ran even on low-traffic deployments |
| Order history, accounting records, staff audit history and provider logs | No universal deletion period is asserted here | Business owner records purpose, jurisdiction, approved duration and disposal owner before any deletion |
| Encrypted database artifacts | Workflow specifies 30 days of artifact retention | Verify expiry and separately inventory downloaded copies. Reapply later erasures before returning a restored copy to service |

Review requests through an authenticated channel. Confirm identity, scope and retention obligations before export or closure. Record dates and outcome rather than the exported content. Use [MaintenanceTasks](../app/Support/MaintenanceTasks.php) and the operations log to distinguish scheduled work from completed cleanup.

## Digital entitlement decisions

- A free preview covers only the configured preview pages. Full reading requires the customer's ebook variant in a qualifying order. A physical copy alone does not grant digital access.
- [EbookLibrary](../app/Services/Ebooks/EbookLibrary.php) accepts paid, processing, shipped and delivered orders. Pending and cancelled orders do not qualify. A returned mixed order with a refunded return preserves access to its ebook.
- Pages must finish rendering before delivery. Verify owner-specific watermarks and synchronized reading progress. Replacing an ebook replaces the rendered pages. Treat reader files separately from public cover assets during backup and recovery.
- [EbookDevices](../app/Services/Ebooks/EbookDevices.php) allows three devices and one customer removal per 30 days. Customer managers may reset devices after verifying the request. A reset changes device registration, never the purchase record.

## Provider access register

This inventory describes intended access from the code and workflows. Verify actual grants in each provider console. Record enabled status, account owner, granted scope, region, retention and next review. Disable unused integrations after checking dependencies.

| Service | Intended permission boundary | Evidence to retain |
| --- | --- | --- |
| GitHub and Actions | Selected repositories, workflow-specific access and restricted backup artifacts | Ruleset summary, app installations and workflow permissions |
| Vercel, Render and database host | Separate preview and production configuration. Only the backend uses database credentials. | Project membership, deployment revision and database role review |
| Object storage | Application-specific storage locations, with separate public and private delivery rules | Storage policy review and restore result |
| Bakong and optional relay | Verify receipts for this merchant. A receipt check does not authorize payouts. | Merchant owner sign-off and settlement reconciliation |
| Telegram and email | Separate shop, support and operational recipients. Approved sender identities only. | Destination review and authorized delivery confirmation |
| Google, Facebook and Turnstile | Approved application origins and sign-in or challenge purposes | Connected domains and granted identity scopes |
| Sentry, uptime and backup monitoring | Error or availability signals with restricted access and limited payloads | Redaction review, retention and last received check-in |
| Optional Gemini integration | Approved search and assistant features only | Enabled flags, data categories and provider processing terms |

## Review calendar

Import [the maintenance calendar](bookly-reviews.ics) once into an owner-controlled calendar. Events begin in January 2027 at 09:00 Cambodia time. The file contains no attendees or external invitations. The owner arranges independent review separately.

| Frequency | Responsible role | Completion record |
| --- | --- | --- |
| Daily | Operations and finance | Backup artifact, monitor check-in, open exceptions and financial close |
| Monday | Engineering | Dependency updates, CI failures, supported runtimes and outstanding fixes |
| First Tuesday monthly | Owner and support lead | Staff permissions, provider access and retention job outcomes |
| First Wednesday quarterly | Operations | Restore rehearsal, alert receipt and incident tabletop exercise |
| First Thursday in January and July | Owner and independent reviewer | Review application controls, data flows, release evidence and prior corrective actions. Record the agreed scope, reviewer, observations, owner and due dates. |

At each meeting review previous actions first. Record the revision, date, decision, accountable person, due date and next review. Reopen incomplete items. Repeat the relevant review after a major payment, identity, hosting or reader change.
