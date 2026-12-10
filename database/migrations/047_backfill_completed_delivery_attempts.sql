-- Migration 047: Backfill Delivery Attempt #1 for Legacy Completed Delivery Orders
-- Reversible: see database/migrations/down/047_backfill_completed_delivery_attempts.down.sql
--
-- Scope:
--   Ensure every completed delivery order (`fulfillment_method = 'delivery'` and
--   `order_status = 'completed'`) with an attributable courier (`delivery_employee_id` or
--   `payment.collected_by_employee_id`) and zero `delivery_attempt` rows has a completed
--   Attempt #1 with valid `dispatched_at` and `completed_at` timestamps.
--   Idempotent: only inserts when no `delivery_attempt` exists for the order.

INSERT INTO delivery_attempt (
    order_id,
    business_unit_id,
    attempt_number,
    courier_employee_id,
    dispatched_by_user_id,
    dispatched_at,
    outcome,
    failure_reason,
    failed_at,
    completed_at,
    confirmed_items_match,
    confirmed_quantities_match,
    confirmed_no_damage,
    confirmed_by_employee_id,
    confirmed_at
)
SELECT
    o.order_id,
    o.business_unit_id,
    1 AS attempt_number,
    COALESCE(o.delivery_employee_id, p.collected_by_employee_id) AS courier_employee_id,
    e.user_account_id AS dispatched_by_user_id,
    COALESCE(o.order_date, p.collected_at, o.updated_at) AS dispatched_at,
    'completed' AS outcome,
    NULL AS failure_reason,
    NULL AS failed_at,
    COALESCE(p.collected_at, o.updated_at, o.order_date) AS completed_at,
    0 AS confirmed_items_match,
    0 AS confirmed_quantities_match,
    0 AS confirmed_no_damage,
    NULL AS confirmed_by_employee_id,
    NULL AS confirmed_at
FROM customer_order o
LEFT JOIN payment p
       ON p.payment_id = (
           SELECT p_sub.payment_id
           FROM payment p_sub
           WHERE p_sub.order_id = o.order_id
             AND p_sub.payment_type = 'payment'
           ORDER BY (p_sub.payment_status = 'completed') DESC, p_sub.payment_id ASC
           LIMIT 1
       )
JOIN employee e
  ON e.employee_id = COALESCE(o.delivery_employee_id, p.collected_by_employee_id)
 AND e.user_account_id IS NOT NULL
WHERE o.fulfillment_method = 'delivery'
  AND o.order_status = 'completed'
  AND NOT EXISTS (
      SELECT 1
      FROM delivery_attempt da
      WHERE da.order_id = o.order_id
  );
