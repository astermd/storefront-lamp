<?php

declare(strict_types=1);

/**
 * `order_lines.emr_product_id`, `emr_variant_id` and `plan_id`: what the EMR
 * calls the thing this line sold.
 *
 * The treatment sync has to say what a Vrio or CheckoutChamp order bought, in
 * the EMR's own ids, and two of its three callers -- the receipt batch and the
 * reconciliation sweep -- run after the cart is gone. The EMR refuses an order
 * synced again with different details, so the ids are kept from the moment of
 * the charge rather than looked up later in a catalog that may have been
 * re-synced since.
 *
 * **Nullable, with no default.** A row written before these columns existed
 * recorded no such ids, and null says exactly that. A line sold one-off has no
 * plan, which is the same null.
 *
 * **No index.** They are read with their order's lines, by `order_id`.
 */
return function (\PDO $pdo, string $driver): void {
    foreach (['emr_product_id', 'emr_variant_id', 'plan_id'] as $column) {
        // Added tolerantly, for the reason 0002, 0003, 0006 and 0007 give:
        // there is no portable "ADD COLUMN IF NOT EXISTS" across the three
        // supported engines, and re-running a migration must be safe.
        try {
            $pdo->exec("ALTER TABLE order_lines ADD COLUMN {$column} VARCHAR(64) NULL");
        } catch (\PDOException) {
            // Already present.
        }
    }
};
