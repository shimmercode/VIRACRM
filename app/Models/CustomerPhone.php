<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * GAP-P2-01 / CR-03-02 — one of a customer's extra phone numbers.
 *
 * WHY THIS IS A ROW AND NOT A FIFTH COLUMN
 * ----------------------------------------
 * §3 asks for «شماره‌های تماس دیگر» — other contact numbers, plural and open
 * ended. Two fixed columns (`mobile`, `phone`) cannot hold a third, and a
 * comma-separated string in one of them breaks the normalised index the
 * duplicate guard depends on.
 *
 * WHAT `normalized` IS FOR
 * ------------------------
 * The same number is typed many ways: `۰۹۱۲ ۱۲۳ ۴۵۶۷`, `0912-1234567`,
 * `+98 912 123 4567`, `00989121234567`. Dedup compares the normalised form, so
 * a person who adds the same client's number with a different separator still
 * gets the "customer already exists" warning.
 *
 * It is nullable on purpose: a number the normaliser cannot reduce to digits
 * (an extension like `021-8877 داخلی ۴`) is still a number somebody needs to
 * see and dial. Losing it to satisfy the index would be the wrong trade.
 */
class CustomerPhone extends Model
{
    protected $fillable = ['customer_id', 'number', 'normalized', 'kind', 'label', 'is_primary'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    protected static function booted(): void
    {
        /*
         * Normalisation happens in the model, not in the controller, so every
         * write path lands the same value — the form, an import, a console
         * command. A controller-level call is the kind of thing that gets
         * forgotten on the second entry point, and then dedup silently stops
         * matching for anything added that way.
         */
        static::saving(function (self $phone): void {
            if (filled($phone->number)) {
                $phone->normalized = self::normalize($phone->number);
            }

            if (blank($phone->kind)) {
                $phone->kind = 'other';
            }
        });
    }

    /**
     * Reduce a typed number to comparable digits.
     *
     * Reuses Customer::normalizeMobile so the country-prefix handling (+98,
     * 0098) is defined in ONE place. Two normalisers that disagree is how a
     * duplicate gets past the guard: the same number stored as `0912…` in one
     * column and `912…` in another never compares equal.
     */
    public static function normalize(?string $value): ?string
    {
        return Customer::normalizeMobile($value);
    }

    /** A label to show when the user did not give one. */
    public function displayKind(): string
    {
        return match ($this->kind) {
            'mobile' => 'موبایل',
            'landline' => 'تلفن ثابت',
            default => 'سایر',
        };
    }
}
