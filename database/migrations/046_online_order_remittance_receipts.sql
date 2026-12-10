-- Migration 046: Online Order Remittance Receipts (Direct-to-Business-Manager Acknowledgment)
-- Reversible: see database/migrations/down/046_online_order_remittance_receipts.down.sql
--
-- Scope:
--   Create append-only `online_order_remittance_receipt` table recording Business Manager
--   receipt acknowledgments for completed non-courier-COD Pet Store online orders
--   (e.g., online-paid delivery/pickup orders and in-store pickup COD orders) that go
--   directly to the Business Manager's Remittances page.
--   Remittance verification remains strictly separate.

CREATE TABLE IF NOT EXISTS online_order_remittance_receipt (
    receipt_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id INT UNSIGNED NOT NULL,
    payment_id INT UNSIGNED NOT NULL,
    business_unit_id INT UNSIGNED NOT NULL,
    acknowledged_by_employee_id INT UNSIGNED NOT NULL,
    acknowledged_by_user_account_id INT UNSIGNED NOT NULL,
    acknowledged_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_online_remit_receipt_order (order_id),
    UNIQUE KEY uk_online_remit_receipt_payment (payment_id),
    INDEX idx_online_remit_receipt_bu_time (business_unit_id, acknowledged_at),
    INDEX idx_online_remit_receipt_emp (acknowledged_by_employee_id),
    INDEX idx_online_remit_receipt_user (acknowledged_by_user_account_id),
    CONSTRAINT fk_online_remit_receipt_order_bu
        FOREIGN KEY (order_id, business_unit_id)
        REFERENCES customer_order (order_id, business_unit_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_online_remit_receipt_payment_order
        FOREIGN KEY (payment_id, order_id)
        REFERENCES payment (payment_id, order_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_online_remit_receipt_bu
        FOREIGN KEY (business_unit_id)
        REFERENCES business_unit (business_unit_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_online_remit_receipt_emp
        FOREIGN KEY (acknowledged_by_employee_id)
        REFERENCES employee (employee_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_online_remit_receipt_user
        FOREIGN KEY (acknowledged_by_user_account_id)
        REFERENCES user_account (user_account_id)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
