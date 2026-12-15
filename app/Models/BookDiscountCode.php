<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A percentage off one book, with an optional last day and a limit on how many readers can use it. */
class BookDiscountCode extends Model
{
    /** Paystack will not take less than this, so a code that would go below it is refused. */
    public const MIN_FINAL_KOBO = 10000;

    protected $fillable = ['sermon_book_id', 'user_id', 'code', 'percent', 'ends_at', 'max_uses', 'active'];

    protected function casts(): array
    {
        return ['percent' => 'integer', 'ends_at' => 'datetime', 'max_uses' => 'integer', 'active' => 'boolean', 'show_on_site' => 'boolean'];
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(SermonBook::class, 'sermon_book_id');
    }

    /** Codes are written in capitals, without spaces. */
    public static function clean(?string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $code) ?? '');
    }

    /** Readers who paid with this code, plus those who started paying in the last two hours and may still finish. */
    public function uses(): int
    {
        return BookSale::query()->where('discount_code_id', $this->id)
            ->where(fn ($q) => $q->where('status', BookSale::PAID)->orWhere(fn ($p) => $p->where('status', BookSale::PENDING)->where('created_at', '>=', now()->subHours(2))))
            ->count();
    }

    public function paidUses(): int
    {
        return BookSale::query()->where('discount_code_id', $this->id)->where('status', BookSale::PAID)->count();
    }

    public function usable(): bool
    {
        return $this->active
            && ($this->ends_at === null || $this->ends_at->isFuture())
            && ($this->max_uses === null || $this->uses() < $this->max_uses);
    }

    /**
     * What a book priced at $priceNaira costs with this code, in kobo. Null when the result would be too small to charge.
     *
     * @return array{original: int, off: int, final: int}|null
     */
    public function discount(int $priceNaira): ?array
    {
        $original = $priceNaira * 100;
        $off = (int) round($original * $this->percent / 100);
        $final = $original - $off;

        return $final >= self::MIN_FINAL_KOBO ? ['original' => $original, 'off' => $off, 'final' => $final] : null;
    }
}
