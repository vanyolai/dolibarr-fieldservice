# Development Guide — FieldService

> Last reviewed: 2026-12-30
>
> FieldService is still pre-stable. Repository state and active PRs must be inspected before every subtree update.

## Repository role

```text
canonical source: vanyolai/dolibarr-fieldservice
source branch:    main
consumer prefix:  htdocs/custom/fieldservice
subtree mode:     squashed
```

The standalone repository must remain authoritative. If an integrated Dolibarr tree contains a newer accepted snapshot than `main`, resolve that drift in this repository before the next normal subtree pull.

## Core architecture

FieldService extends the native Dolibarr **Intervention / Fichinter** object rather than replacing it.

Core concepts stay authoritative:
- Intervention/work sheet: `Fichinter`;
- products: `Product`;
- warehouses/service vehicles: `Entrepot`;
- stock movements: native stock APIs;
- LOT/SN: native batch/serial facilities;
- customer-order origin: `Commande` / `commandedet`.

No modified Dolibarr core files belong in this repository.

A service vehicle is a normal Dolibarr warehouse, not a parallel inventory model.

## Current implementation state

Module version **0.1.0-dev**. `main` is what `vanyolai/dolibarr-production` contains.

`main` contains:
- module skeleton and material data model;
- material usage CRUD with scanner-friendly product entry;
- LOT and serial allocation, atomic creation of batch-managed material lines;
- draft native Shipments kept in step with material usage, with the warehouse and LOT/SN of each line;
- free extra materials next to customer-order lines;
- the date of the material usage as the shipping date;
- Shipment validation, closing and PDF through the core lifecycle when the work order is completed, with the reason shown when it fails;
- billing state apart from work completion, a Billing Queue, and classifying a completed work order as billed by hand;
- links between work orders and customer invoices, with suggested invoices, and a list of invoiced work orders without a linked invoice;
- billing state next to the work order status and in its own column of the work order list (empty before completion), and the number of materials on the tab.

Evidence: tested on a scratch Dolibarr 23 install with a database, and used by the owner on the live system. CI checks PHP syntax only. `test/invoice_service_test.php` tests the invoice links; it needs a scratch Dolibarr with the module enabled and rolls its data back. The other behaviour has no automatic tests.

Known deviation: `FieldServiceShipmentService` sets the shipping date of a draft Shipment with SQL, because `Expedition::setShippingDate()` needs the Shipment permission, which a technician may not have. Decide whether technicians get that permission or the date is set through a core method in another way.

## Invariants

- FieldService never writes Dolibarr stock tables directly.
- Native shipment/stock configuration remains authoritative.
- Material rows and allocations are domain data; stock effects are delegated to native lifecycle/API.
- LOT/SN identity must remain traceable.
- Work completion and invoice classification are separate concerns.
- Do not conflate FieldService billing state with unrelated core Fichinter billed-state backports.
- Other modules should consume FieldService through a provider/service layer, not direct SQL against FieldService tables.

## Roadmap

### Milestone 1 — accept shipment integration
- turn the manual end-to-end checks of the shipment flow into automatic tests;
- verify add/edit/delete synchronization with draft Shipment;
- verify per-line warehouse and LOT/SN;
- verify work-order closure finalizes shipments correctly;
- verify Dolibarr's configured shipment stock timing remains authoritative.

### Milestone 2 — billing lifecycle
- validate Waiting for invoicing / Partially invoiced / Invoiced / No invoicing required;
- verify Billing Queue filters and permissions;
- decide whether Partial/Invoiced should also be derived from invoice lines; invoices are linked as a whole for now.

### Milestone 3 — integration API
- expose stable provider/service methods for:
  - work-sheet/PDF generation;
  - CompletionCertificate/TIG;
  - invoicing preparation;
  - material-cost/reporting consumers.

### Milestone 4 — stock/reversal hardening
- verify retry/idempotency;
- define explicit reversal behavior;
- preserve original movement IDs and LOT/SN history;
- test concurrency and insufficient-stock failures.

### Milestone 5 — release hardening
- update architecture docs to match the accepted shipment model;
- add DB-backed/integrated regression coverage;
- verify HU/EN language keys and permissions;
- only then treat `main` as stable subtree source without special caveats.

## Subtree update

Merge the pull request of the subtree update with a merge commit. After a squash merge the next `git subtree pull` loses its base.

```bash
git subtree pull \
  --prefix=htdocs/custom/fieldservice \
  https://github.com/vanyolai/dolibarr-fieldservice.git \
  main \
  --squash \
  -m "Update FieldService subtree"
```
