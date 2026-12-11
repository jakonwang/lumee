<?php

namespace App\Console\Commands;

use App\Themes\ThemeStock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Make the template library's pictures (config/theme_stock.php) with OpenAI image generation and save them
 * as public/stock/{key}.webp. Run once on a developer machine and commit the files; pictures that already
 * have a file are skipped unless --force. Costs money per picture: --dry-run lists what would be made.
 */
class GenerateStock extends Command
{
    public const ENDPOINT = 'https://api.openai.com/v1/images/generations';

    protected $signature = 'stock:generate
        {--industry= : Only this industry (jewelry, fashion, …)}
        {--role= : Only this kind of picture: hero, scene or product}
        {--limit=0 : Stop after this many pictures}
        {--quality=medium : low, medium or high}
        {--force : Make pictures again that already have a file}
        {--dry-run : List the pictures without making them}';

    protected $description = 'Generate the template library pictures (needs STOCK_OPENAI_KEY)';

    public function handle(): int
    {
        $todo = [];
        foreach (ThemeStock::manifest() as $key => $img) {
            if (($only = $this->option('industry')) && $img['industry'] !== $only) {
                continue;
            }
            if (($role = $this->option('role')) && $img['role'] !== $role) {
                continue;
            }
            if (! $this->option('force') && ThemeStock::file($key) !== null) {
                continue;
            }
            $todo[$key] = $img;
        }
        if (($limit = (int) $this->option('limit')) > 0) {
            $todo = array_slice($todo, 0, $limit, true);
        }
        if (! $todo) {
            $this->info('Nothing to make: every picture has a file.');

            return self::SUCCESS;
        }
        if ($this->option('dry-run')) {
            foreach ($todo as $key => $img) {
                $this->line($key.'  '.self::size($img['role']).'  '.$this->prompt($img));
            }
            $this->info(count($todo).' picture(s) would be made.');

            return self::SUCCESS;
        }

        $apiKey = (string) config('theme_stock.openai_key');
        if ($apiKey === '') {
            $this->error('Set STOCK_OPENAI_KEY (an OpenAI API key) in .env first.');

            return self::FAILURE;
        }

        $failed = 0;
        foreach ($todo as $key => $img) {
            $res = Http::withToken($apiKey)->timeout(240)->post(self::ENDPOINT, [
                'model' => 'gpt-image-1', 'prompt' => $this->prompt($img), 'size' => self::size($img['role']), 'n' => 1,
                'quality' => (string) $this->option('quality'), 'output_format' => 'webp', 'output_compression' => 82,
            ]);
            $bytes = $res->successful() && is_string($b64 = $res->json('data.0.b64_json')) ? base64_decode($b64, true) : false;
            if (! $bytes || ! @getimagesizefromstring($bytes)) {
                $failed++;
                $this->warn($key.': '.mb_substr((string) ($res->json('error.message') ?? 'no picture returned'), 0, 200));

                continue;
            }
            $file = rtrim((string) config('theme_stock.path'), '/\\').'/'.$key.'.webp';
            @mkdir(dirname($file), 0755, true);
            file_put_contents($file, $bytes);
            $this->line($key.'  '.round(strlen($bytes) / 1024).' KB');
        }
        ThemeStock::flush();
        $this->info((count($todo) - $failed).' made, '.$failed.' failed.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function prompt(array $img): string
    {
        $style = (string) config("theme_stock.industries.{$img['industry']}.style");

        return ucfirst($img['prompt']).'. '.ucfirst($style).'. Photorealistic, high-end commercial photography. No text, no logos, no watermarks, no brand names.';
    }

    private static function size(string $role): string
    {
        return $role === 'hero' ? '1536x1024' : '1024x1024';
    }
}
