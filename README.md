# YSRTech A/R Aging Report

A custom Accounts Receivable aging report module for OpenMage/Magento 1 with full backdating (snapshot date) support.

## What It Does

Displays all open (unpaid/partial) orders bucketed into standard A/R aging periods as of any chosen "as-of" date. Only offline/net-terms orders are included: orders paid at checkout (card, PayPal) are left out (System > Configuration > Sales > A/R Aging Report: payment methods to leave out and the order statuses that count as open). Amounts are never added across base currencies: with websites in several currencies, pick the currency on the report.

**Filters:** As of Date, **Website** (orders placed in that website's store views; the currency follows the website's base currency), **Customer Group** (the group recorded on the order) and Currency (when "All Websites"). A one-line description under the page title says which orders are shown, built from the settings.

The report is **order-based**, not invoice-based, so orders that were never formally invoiced in Magento are still captured.

| Aging Period | Description           |
|--------------|-----------------------|
| 0–30 Days    | Current / just issued |
| 31–60 Days   | 1–2 months overdue    |
| 61–90 Days   | 2–3 months overdue    |
| 91–120 Days  | 3–4 months overdue    |
| 120+ Days    | Severely overdue      |

For each customer you see:
- A **summary row** (click to expand) showing Total AR, order count, and aging period sub-totals — sorted by Total AR descending
- **Order detail rows** with: Order #, Order Date, Website, Days Outstanding, Aging Period, Payment Status (Unpaid / Partial), Order Total, Credited and Balance Due

A **Grand Total** row across all aging periods is shown at the bottom of the table.

## Source Data

| Column          | Source                                                                      |
|-----------------|-----------------------------------------------------------------------------|
| Customer name   | `company` → fallback `lastname, firstname` from `sales_flat_order_address` (billing) |
| Order number    | `increment_id` from `sales_flat_order`                                      |
| Order date      | `created_at` from `sales_flat_order`                                        |
| Order total     | `base_grand_total` from `sales_flat_order`                                  |
| Payment method  | `method` from `sales_flat_order_payment`                                    |
| Payment status  | Credit-memo sum vs order total                                              |
| Order status    | Most recent record in `sales_flat_order_status_history` on or before the snapshot date |

## Order Inclusion Criteria

An order appears on the report when **all** of the following are true:

1. **Payment method** is not `authorizenet` (net-terms/offline orders only).
2. **Order date** is on or before the snapshot date.
3. **Historical order status** at the snapshot date is one of:

   | Status              | Meaning                          |
   |---------------------|----------------------------------|
   | `shipped_unpaid`    | Shipped, awaiting payment        |
   | `complete_ship`     | Shipped, not yet reconciled      |
   | `processing`        | In progress                      |
   | `pending`           | Newly placed                     |
   | `pending_payment`   | Awaiting payment confirmation    |
   | `payment_review`    | Under payment review             |
   | `holded`            | On hold                          |

   Orders that have since moved to `complete`, `closed`, `canceled`, or any paid/reconciled status are excluded.

### Historical status resolution

The order status is resolved **as of the snapshot date**, not today's status:

```sql
SELECT sosh.status
FROM   sales_flat_order_status_history sosh
WHERE  sosh.parent_id  = so.entity_id
  AND  sosh.created_at <= :snapshot_date
ORDER BY sosh.created_at DESC, sosh.entity_id DESC
LIMIT  1
```

This means a backdated snapshot (e.g. `2026-01-31`) will correctly show an order as `shipped_unpaid` even if it was later marked `complete_paid`.

### Payment status

| Status  | Condition                                          |
|---------|----------------------------------------------------|
| Unpaid  | No credit memos on the order up to the as-of date  |
| Partial | Credit memo total > 0 but < order `base_grand_total` |

All totals use the **balance due**: `base_grand_total` minus credit memos. Only credit memos created on or before the as-of date count, so a backdated report shows the balance as it stood then. Orders fully covered by credit memos are excluded entirely.

## Installation

1. Copy the contents of the `app/` directory into your OpenMage/Magento root `app/` directory.
2. Clear cache: **System → Cache Management → Flush All**, or delete `var/cache/`.
3. Log out and back into the admin panel.

## How to Access

Navigate to **Sales → A/R Aging Report** in your admin panel.

## Requirements

- OpenMage LTS 19.x or 20.x / Magento 1.7.x – 1.9.x
- PHP 7.0+

## License

MIT License — see [LICENSE](LICENSE) for details.
