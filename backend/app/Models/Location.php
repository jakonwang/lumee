<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A physical place that holds stock: a shop (门店), a warehouse (仓库) or a pop-up. Shops can offer local pickup;
 * locations that "ship online" fulfil web orders for their markets (see App\Inventory\Locations / OrderRouting).
 */
class Location extends Model
{
    use BelongsToStore;

    public const TYPES = ['store', 'warehouse', 'popup'];

    public const MAX = 50;

    protected $fillable = [
        'name', 'code', 'type', 'country', 'address', 'lat', 'lng', 'hours', 'timezone', 'pickup_enabled', 'pickup_lead_minutes',
        'pickup_instructions', 'ships_online', 'market_ids', 'priority', 'active', 'position', 'show_on_locator', 'pickup_requires_stock',
    ];

    protected function casts(): array
    {
        return [
            'address' => 'array', 'hours' => 'array', 'market_ids' => 'array', 'lat' => 'float', 'lng' => 'float',
            'pickup_enabled' => 'boolean', 'ships_online' => 'boolean', 'active' => 'boolean',
            'show_on_locator' => 'boolean', 'pickup_requires_stock' => 'boolean',
            'pickup_lead_minutes' => 'integer', 'priority' => 'integer', 'position' => 'integer',
        ];
    }

    public function levels(): HasMany
    {
        return $this->hasMany(InventoryLevel::class);
    }

    /** Does this location serve the market? (empty market_ids = every market; null market = the main site) */
    public function servesMarket(?int $marketId): bool
    {
        $ids = (array) $this->market_ids;
        if ($ids === []) {
            return true;
        }

        return $marketId !== null && in_array($marketId, array_map('intval', $ids), true);
    }

    /** One line of the address: "12 Greek St, W1D 4DH London". */
    public function addressLine(): string
    {
        $a = (array) $this->address;

        return implode(', ', array_filter([
            trim(($a['address1'] ?? '').' '.($a['address2'] ?? '')), trim(($a['zip'] ?? '').' '.($a['city'] ?? '')), $a['province'] ?? null,
        ], fn ($v) => trim((string) $v) !== ''));
    }

    /** Opening hours as 7 entries [{day 0-6 (Sunday = 0), open "10:00", close "19:00", closed}], or [] when not set. */
    public function days(): array
    {
        $days = (array) ($this->hours['days'] ?? []);
        if (! $days) {
            return [];
        }
        $byDay = collect($days)->keyBy(fn ($d) => (int) ($d['day'] ?? 0));

        return array_map(fn ($i) => [
            'day' => $i, 'open' => $byDay[$i]['open'] ?? null, 'close' => $byDay[$i]['close'] ?? null,
            'closed' => (bool) ($byDay[$i]['closed'] ?? empty($byDay[$i]['open'] ?? null)),
        ], range(0, 6));
    }

    /** Is it open at this moment (in the location's own time zone)? Unknown hours count as open. */
    public function isOpenAt(CarbonInterface $at): bool
    {
        $days = $this->days();
        if (! $days) {
            return true;
        }
        $local = $at->copy()->setTimezone($this->timezone ?: ($this->store?->timezone ?: 'UTC'));
        $d = $days[$local->dayOfWeek];
        if ($d['closed'] || ! $d['open'] || ! $d['close']) {
            return false;
        }
        $now = $local->format('H:i');

        return $d['close'] > $d['open'] ? ($now >= $d['open'] && $now < $d['close']) : ($now >= $d['open'] || $now < $d['close']);   // past midnight
    }

    /**
     * Opening hours for shoppers, days with the same hours grouped ("Mon–Fri 10:00–19:00 · Sat 10:00–17:00"),
     * then the free note. Day names in the given locale.
     */
    public function hoursFor(?string $locale = null): string
    {
        $locale = $locale ?: app()->getLocale();
        $parts = [];
        $days = $this->days();
        if ($days) {
            $name = fn (int $d) => Carbon::create(2024, 1, 7 + $d)->locale($locale)->isoFormat('ddd');   // 2024-01-07 was a Sunday
            $groups = [];
            foreach ([1, 2, 3, 4, 5, 6, 0] as $d) {   // Monday first
                $label = $days[$d]['closed'] ? null : $days[$d]['open'].'–'.$days[$d]['close'];
                $last = array_key_last($groups);
                if ($last !== null && $groups[$last]['label'] === $label) {
                    $groups[$last]['to'] = $d;
                } else {
                    $groups[] = ['from' => $d, 'to' => $d, 'label' => $label];
                }
            }
            foreach ($groups as $g) {
                if ($g['label'] !== null) {
                    $parts[] = $name($g['from']).($g['to'] !== $g['from'] ? '–'.$name($g['to']) : '').' '.$g['label'];
                }
            }
        }
        $note = trim((string) ($this->hours['note'] ?? ''));
        if ($note !== '') {
            $parts[] = $note;
        }

        return implode(' · ', $parts);
    }

    public function tz(): string
    {
        return $this->timezone ?: ($this->store?->timezone ?: 'UTC');
    }

    /**
     * Open now / closes at / opens at, for the store locator: {open: ?bool (null = hours unknown), closes: "19:00"|null,
     * opens: "10:00"|null, opens_day: 0-6|null (when it next opens on another day), today: "10:00–19:00"|null}.
     */
    public function openState(?CarbonInterface $at = null): array
    {
        $days = $this->days();
        if (! $days) {
            return ['open' => null, 'closes' => null, 'opens' => null, 'opens_day' => null, 'today' => null];
        }
        $local = ($at ?? now())->copy()->setTimezone($this->tz());
        $d = $days[$local->dayOfWeek];
        $today = $d['closed'] ? null : $d['open'].'–'.$d['close'];
        if ($this->isOpenAt($local)) {
            return ['open' => true, 'closes' => $d['close'], 'opens' => null, 'opens_day' => null, 'today' => $today];
        }
        if (! $d['closed'] && $d['open'] && $local->format('H:i') < $d['open']) {
            return ['open' => false, 'closes' => null, 'opens' => $d['open'], 'opens_day' => null, 'today' => $today];   // later today
        }
        for ($i = 1; $i <= 7; $i++) {
            $n = $days[($local->dayOfWeek + $i) % 7];
            if (! $n['closed'] && $n['open']) {
                return ['open' => false, 'closes' => null, 'opens' => $n['open'], 'opens_day' => ($local->dayOfWeek + $i) % 7, 'today' => $today];
            }
        }

        return ['open' => false, 'closes' => null, 'opens' => null, 'opens_day' => null, 'today' => $today];
    }

    public function phone(): ?string
    {
        $p = trim((string) ($this->address['phone'] ?? ''));

        return $p !== '' ? $p : null;
    }

    public function hasCoordinates(): bool
    {
        return $this->lat !== null && $this->lng !== null;
    }

    /** Google Maps directions to the shop (coordinates when set, else the address). */
    public function directionsUrl(): string
    {
        $dest = $this->hasCoordinates() ? $this->lat.','.$this->lng : $this->addressLine().', '.($this->address['city'] ?? '').' '.$this->country;

        return 'https://www.google.com/maps/dir/?api=1&destination='.rawurlencode(trim($dest, ' ,'));
    }

    /** OpenStreetMap embed (no API key) centred on the shop, or null without coordinates. */
    public function mapEmbedUrl(): ?string
    {
        if (! $this->hasCoordinates()) {
            return null;
        }
        $d = 0.006;

        return 'https://www.openstreetmap.org/export/embed.html?bbox='.implode('%2C', [round($this->lng - $d, 6), round($this->lat - $d / 2, 6), round($this->lng + $d, 6), round($this->lat + $d / 2, 6)])
            .'&layer=mapnik&marker='.$this->lat.'%2C'.$this->lng;
    }

    /** Ready-for-pickup estimate in hours (rounded up, at least 1) from the lead time. */
    public function leadHours(): int
    {
        return max(1, (int) ceil(((int) $this->pickup_lead_minutes) / 60));
    }
}
