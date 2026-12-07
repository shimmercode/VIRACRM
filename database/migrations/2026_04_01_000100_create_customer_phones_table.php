<?php

declare(strict_types=1);

use App\Support\Migrations\ViraMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GAP-P2-01 / CR-03-02 — a customer may have more than two phone numbers.
 *
 * THE GAP THIS CLOSES
 * -------------------
 * §3 says: «شماره تماس و در صورت نیاز **شماره‌های تماس دیگر** مشتری.» — a contact
 * number, and if needed, OTHER contact numbers.
 *
 * The table had exactly two columns, `mobile` and `phone`. So "other numbers"
 * had nowhere to go: a secretary's line, a second mobile, the number the client
 * actually answers on, a warehouse phone. A staff member facing that form had
 * three options and all of them are bad:
 *
 *   - put two numbers in one column, and break every normalised search on it;
 *   - drop the number, and lose information the client asked us to keep;
 *   - write it in `notes`, where it is unsearchable and unclickable.
 *
 * WHY A TABLE AND NOT A JSON COLUMN
 * ---------------------------------
 * The same reasoning as `customer_websites`: numbers are searched, deduplicated
 * and displayed individually, so they need to be rows. A JSON blob would make
 * "find the customer with this number" a full scan with string matching, which
 * is exactly the query the duplicate guard depends on.
 *
 * WHY `mobile` / `phone` ON `customers` STAY
 * ------------------------------------------
 * They are the two the form has always had and the two the dedup index is built
 * from (`normalized_mobile`). This table is additive: it holds the EXTRA
 * numbers. Backfilling the two existing columns into it and then deleting them
 * would be a bigger change with no benefit — the dedup path, the search index
 * and the import/export all read them, and a migration that rewrites the shape
 * of a working feature to gain nothing is how a release breaks.
 *
 * The UI presents one list; `Customer::allPhones()` merges the two columns and
 * these rows so nothing duplicates in the display.
 */
return new class extends ViraMigration
{
    /** Owner decision C-4 grants this token, and only with a matching nonce. */
    public function gateToken(): string
    {
        return 'customer_phones';
    }

    protected function upGuarded(): void
    {
        Schema::create('customer_phones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();

            // As typed, for display and dialling: keeps leading zeros and any
            // separators the client uses.
            $table->string('number', 32);

            // Normalised for matching: bare digits, Iranian trunk prefix applied.
            // Nullable because a number the normaliser cannot make sense of is
            // still a number somebody needs to see.
            $table->string('normalized', 16)->nullable();

            $table->string('kind', 16)->default('other'); // mobile | landline | other
            $table->string('label')->nullable();          // 'دفتر', 'انبار', 'منشی'
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            // The dedup guard searches this column; without the index it is a
            // full table scan on every customer create.
            $table->index(['normalized']);
            $table->index(['customer_id', 'is_primary']);
        });
    }

    protected function downGuarded(): void
    {
        Schema::dropIfExists('customer_phones');
    }
};
