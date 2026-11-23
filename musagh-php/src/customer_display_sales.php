<?php
/*
 * Connects the real sales page (sales.php and the team's employee workflow in employee_sales.php) to the
 * customer display of the cashier TAB that sends the request.
 *
 * ONE PRICE CALCULATION
 *   The display never prices anything itself. When the sales page asks for a quote ("quote" operation),
 *   employee_quote() prices the cart once with employee_build_quote() (the same function checkout uses) and
 *   hands that result to publish_sales_quote_to_display(), which shows it on the tab's display. The cashier
 *   receives the same numbers in the same answer.
 *
 *   Exception: an item's discount above the branch limit that the manager has NOT approved (pending, rejected
 *   or not requested) is not shown to the customer. The display then shows that item priced by the same function
 *   without its discount. Once approved, the next quote shows the approved discount.
 *
 *   The LAST item of the cart (the item scanned or rescanned last) is the "current" item of the display.
 *
 * WHICH DISPLAY
 *   The request carries the tab's X-Cashier-Context / X-Cashier-Nonce headers and the update number in
 *   X-Display-Seq (a header, so it is not part of the checkout's idempotency payload). The display must belong
 *   to this sign-in session, account, tab and branch (find_cashier_display_for_request()). A request without
 *   these headers simply has no display: the sale itself works the same with or without a display.
 *
 * AFTER CHECKOUT
 *   show_sale_thank_you_on_display() runs only after employee_checkout() returned, i.e. after the sale was
 *   saved and committed. If saving fails, employee_checkout() throws, this is never reached, and the display
 *   keeps the quotation.
 */

require_once __DIR__ . '/customer_display.php';
require_once __DIR__ . '/employee_sales.php';

/** The update number from the X-Display-Seq header, or 0 when missing or malformed. */
function read_display_seq_header(): int
{
    $text = (string) ($_SERVER['HTTP_X_DISPLAY_SEQ'] ?? '');
    return preg_match('/^[1-9][0-9]{0,17}$/', $text) === 1 ? (int) $text : 0;
}

/**
 * The display of the tab that sent this request, if it may show a sale of $branch_id.
 * Returns ['display' => row] or ['status' => 'none' | 'closed' | 'moved' | 'other_branch'].
 */
function find_sales_display(array $account, int $branch_id): array
{
    [$context] = read_cashier_context_headers();
    if ($context === '' || read_display_seq_header() === 0) {
        return ['status' => 'none'];   // This tab has no display open
    }
    $found = find_cashier_display_for_request($account);
    if (isset($found['error'])) {
        return ['status' => $found['error'] === 'CONTEXT_MOVED' ? 'moved' : 'closed'];
    }
    if ((int) $found['display']['branch_id'] !== $branch_id) {
        return ['status' => 'other_branch'];
    }
    return $found;
}

/**
 * For employee_quote(): a function that shows the priced cart on the tab's display.
 * It returns the display status for the cashier: 'published', 'stale' (a newer update was already shown),
 * 'none', 'closed', 'moved', 'other_branch' or 'error'. A display problem never makes the quote itself fail.
 */
function publish_sales_quote_to_display(array $account, array $input): callable
{
    return function (array $actor, array $quote, array $response) use ($account, $input): string {
        try {
            $found = find_sales_display($account, (int) $actor['branch_id']);
            if (!isset($found['display'])) {
                return $found['status'];
            }
            // A discount above the limit that is not approved (pending, rejected or never requested) never reaches the
            // customer: those items are priced by the same function WITHOUT their discount. Valid discounts stay.
            $note = '';
            $blocked = [];
            foreach ($response['lines'] as $line) {
                if ($line['needs_approval'] && ($line['approval']['status'] ?? '') !== 'approved') {
                    $blocked[(int) $line['item_id']] = true;
                }
            }
            if ($blocked !== []) {
                $entries = array_map(function ($entry) use ($blocked) {
                    if (is_array($entry) && isset($blocked[(int) ($entry['item_id'] ?? 0)])) {
                        $entry['discount_bhd'] = '0';
                    }
                    return $entry;
                }, $input['line_discounts'] ?? []);
                $quote = employee_build_quote($actor, ['item_ids' => $input['item_ids'], 'line_discounts' => $entries]);
                $note = 'pending';
            }
            // employee_build_quote() sorts the items by ID; the customer sees them in the order they were scanned
            $position = array_flip(array_map('intval', $input['item_ids']));
            $indexes = array_keys($quote['items']);
            usort($indexes, fn ($a, $b) => $position[(int) $quote['items'][$a]['id']] <=> $position[(int) $quote['items'][$b]['id']]);
            $items = array_map(fn ($i) => $quote['items'][$i], $indexes);
            $lines = array_map(fn ($i) => $quote['lines'][$i], $indexes);

            $quotation = quotation_for_customer($items, ['lines' => $lines, 'totals' => $quote['totals']],
                get_tax_rule($quote['settings']), $quote['rate'], list_item_types((int) $actor['shop_id']), $note);
            $published = publish_customer_display_quotation($found['display'], read_display_seq_header(), $quotation, $items);
            return $published['version'] === null ? 'stale' : 'published';
        } catch (Throwable $error) {
            error_log('Musagh customer display publish error: ' . $error->getMessage());
            return 'error';
        }
    };
}

/**
 * Call with the result of employee_checkout(): the sale is already saved (committed).
 * Shows the thank-you screen on the display of the tab that completed the sale, then the welcome screen.
 * Returns the checkout result with 'customer_display' => status added. A display problem is only logged:
 * the sale stays saved and the cashier still gets the invoice.
 */
function show_sale_thank_you_on_display(array $account, array $checkout_result): array
{
    $status = 'none';
    try {
        // Managers' account rows have no branch_id. Read the committed sale's branch (also on a retry),
        // rather than the session's possibly changed branch or a client-supplied branch.
        $statement = get_database_connection()->prepare('SELECT branch_id FROM sales WHERE id = :id AND shop_id = :shop AND account_id = :actor');
        $statement->execute(['id' => $checkout_result['sale_id'], 'shop' => $account['shop_id'], 'actor' => $account['id']]);
        $branch_id = $statement->fetchColumn();
        $found = $branch_id === false ? ['status' => 'none'] : find_sales_display($account, (int) $branch_id);
        if (isset($found['display'])) {
            $status = show_customer_display_thank_you($found['display'], read_display_seq_header()) === null ? 'stale' : 'thank_you';
        } else {
            $status = $found['status'];
        }
    } catch (Throwable $error) {
        error_log('Musagh customer display thank-you error: ' . $error->getMessage());
        $status = 'error';
    }
    return $checkout_result + ['customer_display' => $status];
}
