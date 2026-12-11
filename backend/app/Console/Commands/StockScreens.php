<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Themes\ThemeService;
use App\Themes\ThemeStock;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Screenshot every industry template for the template library's cards: each one's preview on a demo
 * store, taken with headless Edge / Chrome and saved as public/stock/screens/{key}.webp (+ -mobile).
 * Run on a developer machine against a running storefront whose store has products (the sample
 * catalogue will do), after stock:generate, and commit the files.
 */
class StockScreens extends Command
{
    private const BROWSERS = [
        'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe', 'C:\Program Files\Microsoft\Edge\Application\msedge.exe',
        'C:\Program Files\Google\Chrome\Application\chrome.exe', '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    ];

    protected $signature = 'stock:screens
        {store : Handle or id of the store the templates are previewed on}
        {--only= : One template key}
        {--browser= : Path to Edge / Chrome (found automatically when left out)}
        {--force : Take screenshots again that already have a file}';

    protected $description = 'Screenshot the industry templates for the template library cards';

    public function handle(ThemeService $themes): int
    {
        $arg = (string) $this->argument('store');
        $store = Store::where('handle', $arg)->first() ?? (ctype_digit($arg) ? Store::find((int) $arg) : null);
        if (! $store) {
            $this->error("No store [$arg].");

            return self::FAILURE;
        }
        $browser = $this->option('browser') ?: collect(self::BROWSERS)->first(fn ($b) => is_file($b));
        if (! $browser || ! is_file($browser)) {
            $this->error('Edge / Chrome not found: pass --browser=<path>.');

            return self::FAILURE;
        }

        $dir = rtrim((string) config('theme_stock.path'), '/\\').'/'.trim((string) config('theme_stock.screens'), '/');
        @mkdir($dir, 0755, true);
        $keys = array_filter(array_keys(config('theme_presets.presets')), fn ($k) => ! $this->option('only') || $k === $this->option('only'));
        $failed = 0;
        foreach ($keys as $key) {
            $url = $store->storefrontUrl().'/?_preview='.$themes->previewToken($store, 'p-'.$key);
            // [file suffix, window, saved width]
            foreach ([['', [1280, 1500], 800], ['-mobile', [390, 844], 390]] as [$suffix, $window, $width]) {
                $file = "$dir/$key$suffix.webp";
                if (is_file($file) && ! $this->option('force')) {
                    continue;
                }
                if (! $this->shoot($browser, $url, $window, $width, $file)) {
                    $failed++;
                    $this->warn("$key$suffix: no screenshot");

                    continue;
                }
                $this->line("$key$suffix  ".round(filesize($file) / 1024).' KB');
            }
        }
        ThemeStock::flush();
        $this->info($failed ? "$failed failed." : 'Done.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function shoot(string $browser, string $url, array $window, int $width, string $file): bool
    {
        $png = tempnam(sys_get_temp_dir(), 'shot').'.png';
        $profile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lumee-shots-profile';
        $p = new Process([
            $browser, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--no-first-run', '--force-prefers-reduced-motion',
            '--user-data-dir='.$profile, '--window-size='.$window[0].','.$window[1], '--virtual-time-budget=8000',
            '--screenshot='.$png, $url,
        ]);
        $p->setTimeout(90);
        $p->run();
        $src = is_file($png) ? @imagecreatefromstring((string) file_get_contents($png)) : false;
        @unlink($png);
        if (! $src) {
            return false;
        }
        $out = imagescale($src, min($width, imagesx($src)));

        return $out && imagewebp($out, $file, 80);
    }
}
