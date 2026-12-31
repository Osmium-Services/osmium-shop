---
title: Process and dispatch an order
tags: orders, dispatch, tracking, carrier, invoice, despatch note, refund, paid, pending
page: admin/shop/orders, admin/shop/orders/view
---

Open **Orders**. The tiles at the top show orders **Awaiting dispatch** (paid, not yet sent), **Paid, last 30 days**, **Pending** (started, never paid) and **Refunded**. You can filter the list by status.

## Dispatch an order

1. Open the order. It lists the items, quantities, VAT, any discount, delivery and **Total paid**.
2. Under **Fulfilment**, enter the **Carrier** and the **Tracking reference**.
3. Press **Mark dispatched**. The customer is emailed their tracking details.

If the email fails to send, you are told, and the order is still marked dispatched.

## Orders on hold

When PayPal or Stripe says a payment was disputed or reversed, the order shows **On hold** with the reason, and a note is added under **Internal notes**. It cannot be marked dispatched.

If the dispute is settled in your favour, the hold is released for you. Otherwise settle it with the payment provider, then press **Release hold** under **Payment**. If the money went back to the customer, use **Record a refund** instead.

## A payment for a closed order

If a payment arrives after an order failed or was cancelled, a note is added under **Internal notes** and the status stays the same. Check the payment with the payment provider, then refund it or contact the customer.

## Print paperwork

Use **Print invoice** or **Print despatch note** on the order.

## Test payments

An order paid through a payment provider's test mode shows **Test payment**. No real money was taken, and it cannot be marked dispatched.
