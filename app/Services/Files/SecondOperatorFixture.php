<?php

namespace App\Services\Files;

/**
 * The password a SECOND real user uses in HTTP-level fixtures.
 *
 * It lives in the application tree only because the PHP fixture and the Node
 * flow have to agree on one string, and neither can import the other. It is not
 * a default account: `firstOrCreate` only ever touches a user literally named
 * `operator2`, which no seeder or installer creates. If you are reading this in
 * a production checkout, grep for `operator2` — there should be no such row.
 */
final class SecondOperatorFixture
{
    public const USERNAME = 'operator2';

    public const PASSWORD = 'Operator2-Flow-Fixture-Pass';

    /**
     * A user holding NO file grant and NO role.
     *
     * T-WS-11 needs somebody the permission walk can say no to. The lock and
     * move tests need somebody it says yes to. Two accounts, because one account
     * cannot prove both and the difference between "denied" and "allowed" is the
     * entire requirement.
     */
    public const OUTSIDER_USERNAME = 'outsider';

    public const OUTSIDER_PASSWORD = 'Outsider-Flow-Fixture-Pass';
}
