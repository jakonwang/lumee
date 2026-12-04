<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** A section the merchant saved to the store's library ({type, settings, blocks}, sanitized for "theme"). */
class ThemeSavedSection extends Model
{
    use BelongsToStore;

    /** How many a store can keep. */
    public const MAX = 100;

    protected $fillable = ['name', 'type', 'theme', 'section', 'created_by'];

    protected function casts(): array
    {
        return ['section' => 'array'];
    }

    /** @return array{id:int, name:string, type:string, theme:string, section:array, created_at:mixed} */
    public function toApi(): array
    {
        $s = (array) $this->section;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'theme' => $this->theme,
            'section' => ['type' => (string) ($s['type'] ?? $this->type), 'settings' => (object) ($s['settings'] ?? []), 'blocks' => array_values((array) ($s['blocks'] ?? []))],
            'created_at' => $this->created_at,
        ];
    }
}
