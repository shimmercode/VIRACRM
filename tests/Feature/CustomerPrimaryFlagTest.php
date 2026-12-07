<?php

namespace Tests\Feature;

use App\Http\Requests\Customer\StoreCustomerRequest;
use Tests\ViraTestCase;

/**
 * REQ-03 — the "primary contact detail" flag must land on exactly one row.
 *
 * THE BUG THIS CLASS EXISTS FOR
 * -----------------------------
 * `StoreCustomerRequest::websiteRows()` computed the flag as `$index === 0`, where
 * `$index` is the key the FORM submitted. Rows that are skipped for being blank —
 * and a form usually has a spare blank row — shift that key away from the first
 * row that is actually kept. The result:
 *
 *   submitted:   websites[0]=blank, websites[1]=example.com, websites[2]=shop.example.com
 *   stored:      two rows, both is_primary = false
 *
 * The customer then has no primary website, and every consumer that treats "the
 * primary one" as meaningful — display order, the form's default selection, the
 * export — silently picks by row order instead.
 *
 * `phoneRows()` in the same class already used the correct pattern: a flag
 * flipped after the first row is appended. The two methods disagreed, which is
 * exactly how one of them stayed wrong for as long as it did. This test pins
 * both to the same contract, so a future edit to either one has to keep both
 * true.
 *
 * WHAT IS AND IS NOT PROVEN HERE
 * ------------------------------
 * These are unit-level assertions on the row builders — the transformation that
 * decides the flag. They do not exercise the database. The persistence path
 * (`CustomerController::store()` / `update()`, both already wrapped in
 * `DB::transaction`) is covered by CustomerDeduplicationTest.
 *
 * The database still permits two primaries. That is a separate, deliberate
 * decision: unlike contract templates there is no client rule that "a customer
 * must have exactly one primary site", the importers can legitimately arrive with
 * none, and a partial unique index would make a legitimate import fail. The
 * application therefore enforces "at most one, and the first non-blank one" —
 * and this class is where that promise is written down.
 */
final class CustomerPrimaryFlagTest extends ViraTestCase
{
    private function rows(array $websites): array
    {
        $request = StoreCustomerRequest::create('/customers', 'POST', ['websites' => $websites]);

        return $request->websiteRows();
    }

    private function primaryCount(array $rows): int
    {
        return count(array_filter($rows, fn (array $r) => $r['is_primary'] === true));
    }

    public function run(): void
    {
        $this->scenarioFirstRowBlankStillYieldsOnePrimary();
        $this->scenarioOrdinaryCase();
        $this->scenarioNonSequentialKeys();
        $this->scenarioAllBlankYieldsNoRows();
        $this->scenarioPhonesAndWebsitesAgree();
    }

    /**
     * W-01 — THE BUG. A blank first row must not cost the customer its primary.
     */
    private function scenarioFirstRowBlankStillYieldsOnePrimary(): void
    {
        $rows = $this->rows([
            0 => ['url' => '', 'label' => ''],
            1 => ['url' => 'https://example.com', 'label' => 'سایت اصلی'],
            2 => ['url' => 'https://shop.example.com', 'label' => 'فروشگاه'],
        ]);

        $this->assertSame(2, count($rows), 'W-01 the blank row is dropped, the two real ones are kept');
        $this->assertSame(1, $this->primaryCount($rows),
            'W-01 exactly one row is primary even though the SUBMITTED index 0 was blank'
            . ' (before the fix this was 0, so the customer had no primary website)');
        $this->assertSame('https://example.com', $rows[0]['url'],
            'W-01 the first KEPT row is the primary one');
        $this->assertTrue($rows[0]['is_primary'], 'W-01 ... and it is flagged');
        $this->assertFalse($rows[1]['is_primary'], 'W-01 the second row is not primary');
    }

    /** W-02 — the unremarkable case must keep working exactly as before. */
    private function scenarioOrdinaryCase(): void
    {
        $rows = $this->rows([
            0 => ['url' => 'https://a.example', 'label' => ''],
            1 => ['url' => 'https://b.example', 'label' => ''],
        ]);

        $this->assertSame(2, count($rows), 'W-02 both rows kept');
        $this->assertSame(1, $this->primaryCount($rows), 'W-02 one primary');
        $this->assertTrue($rows[0]['is_primary'], 'W-02 the first is primary');
        $this->assertFalse($rows[1]['is_primary'], 'W-02 the second is not');
    }

    /**
     * W-03 — the form re-indexes after the UI removes a row. A key of 0 may never
     * be submitted at all.
     */
    private function scenarioNonSequentialKeys(): void
    {
        $rows = $this->rows([
            3 => ['url' => 'https://c.example', 'label' => ''],
            7 => ['url' => 'https://d.example', 'label' => ''],
        ]);

        $this->assertSame(2, count($rows), 'W-03 rows submitted under keys 3 and 7 are both kept');
        $this->assertSame(1, $this->primaryCount($rows),
            'W-03 one of them is primary (with $index === 0, neither was)');
        $this->assertTrue($rows[0]['is_primary'], 'W-03 the first kept row is primary');
    }

    /** W-04 — nothing to store must be an empty list, not a phantom primary. */
    private function scenarioAllBlankYieldsNoRows(): void
    {
        $rows = $this->rows([
            0 => ['url' => '', 'label' => ''],
            1 => ['url' => '   ', 'label' => ''],
        ]);

        $this->assertSame(0, count($rows), 'W-04 whitespace-only URLs are not stored');
        $this->assertSame(0, $this->primaryCount($rows), 'W-04 and no primary is invented for an empty set');
    }

    /**
     * W-05 — phoneRows() and websiteRows() must obey the same contract.
     *
     * They disagreed once, and that is the whole reason this class exists. Tying
     * them together means an edit that breaks one of them fails here rather than
     * waiting for a user to notice a customer with no primary contact.
     */
    private function scenarioPhonesAndWebsitesAgree(): void
    {
        $request = StoreCustomerRequest::create('/customers', 'POST', [
            'websites' => [
                0 => ['url' => ''],
                1 => ['url' => 'https://example.com'],
            ],
            'phones' => [
                0 => ['number' => ''],
                1 => ['number' => '0912 345 6789'],
            ],
        ]);

        $web = $request->websiteRows();
        $phones = $request->phoneRows();

        $this->assertSame(1, count($web), 'W-05 one website kept');
        $this->assertSame(1, count($phones), 'W-05 one phone kept');
        $this->assertTrue($web[0]['is_primary'], 'W-05 the website is primary');
        $this->assertTrue($phones[0]['is_primary'], 'W-05 the phone is primary');
        $this->assertSame(
            $this->primaryCount($web),
            $this->primaryCount($phones),
            'W-05 the two row builders agree on how many rows are primary',
        );
    }
}
