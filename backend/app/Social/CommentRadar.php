<?php

namespace App\Social;

use App\Ai\AiModels;
use App\Content\BrandKit;
use App\LeadFinder\LeadAi;
use App\LeadFinder\Sources\WebSearchSource;
use App\Marketing\Creators;
use App\Markets\MarketFit;
use App\Models\CommentOpportunity;
use App\Models\CommentWatch;
use App\Models\Creator;
use App\Models\Store;
use App\Research\SerpApi;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Comment opportunities (评论机会): new videos about what the store sells, where a useful comment from the brand's
 * own account is seen by people already interested in the topic.
 *
 * Videos are found through SerpApi (YouTube search; Google results for TikTok and Instagram Reels), scored by how
 * fresh and on topic they are and whether a comment still gets seen, and the best new ones get a draft from Claude.
 * A person reads the draft, posts it from the brand's account and marks it done. lumee does not post comments on
 * other people's videos and has no multi-account posting: that is spam on every network, gets accounts and the
 * store's domain blocked, and the drafts are written to be worth reading instead (no links, no contact details).
 */
class CommentRadar
{
    public const PLATFORMS = ['youtube', 'tiktok', 'instagram'];

    /** Keywords a store can watch. */
    public const MAX_WATCHES = 10;

    /** New videos that get a draft straight after a search (one Claude call). */
    public const DRAFTS_PER_SEARCH = 8;

    /** Only videos scoring at least this get a draft without being asked. */
    public const DRAFT_MIN_SCORE = 50;

    /** Comments a day from one account that still read as a person, not a campaign (shown as a guide, not enforced). */
    public const DAILY_GUIDE = 30;

    public function __construct(private LeadAi $ai) {}

    /** @return array{found: int, new: int, drafted: int} */
    public function run(Store $store, CommentWatch $watch): array
    {
        $api = SerpApi::for($store) ?? throw new RuntimeException(__('还没有配置 SerpApi Key（在「获客雷达 › 设置」里填写）'));
        $found = [];
        foreach (array_intersect(self::PLATFORMS, (array) $watch->platforms) as $platform) {
            foreach ($this->videos($api, $platform, $watch->keyword, $watch->country) as $v) {
                $found[$platform.':'.$v['external_id']] = $v + ['platform' => $platform];
            }
        }
        $new = [];
        foreach ($found as $v) {
            $o = CommentOpportunity::withoutGlobalScope('store')->firstOrNew(['store_id' => $store->id, 'platform' => $v['platform'], 'external_id' => $v['external_id']]);
            if ($o->exists) {
                $o->forceFill(['views' => $v['views'] ?? $o->views])->save();   // seen before: only the numbers move

                continue;
            }
            $o->forceFill([...$v, 'store_id' => $store->id, 'comment_watch_id' => $watch->id, 'keyword' => $watch->keyword, 'country' => $watch->country, 'status' => 'new']);
            self::score($o);
            $o->save();
            $new[] = $o;
        }
        $watch->forceFill(['last_run_at' => now(), 'error' => null])->save();

        $best = collect($new)->where('score', '>=', self::DRAFT_MIN_SCORE)->sortByDesc('score')->take(self::DRAFTS_PER_SEARCH)->values()->all();
        $drafted = 0;
        if ($best && LeadAi::ready($store)) {
            // The videos are saved either way: a failed AI call only means no drafts yet
            $drafted = (int) rescue(fn () => $this->write($store, $best), 0);
        }

        return ['found' => count($found), 'new' => count($new), 'drafted' => $drafted];
    }

    /** @return array<int, array{external_id: string, url: string, title: string, channel: ?string, channel_url: ?string, snippet: ?string, published_at: ?CarbonImmutable, views: ?int}> */
    private function videos(SerpApi $api, string $platform, string $keyword, string $country): array
    {
        if ($platform === 'youtube') {
            return array_values(array_filter(array_map(fn ($v) => self::fromYouTube((array) $v), (array) ($api->youtube($keyword, $country)['video_results'] ?? []))));
        }
        $site = $platform === 'tiktok' ? 'site:tiktok.com inurl:video' : 'site:instagram.com/reel';
        // English result pages, so that Google's dates ("3 days ago") can be read; the keyword decides the videos' language
        $results = (array) ($api->google($site.' '.$keyword, $country, 'en', 0, 'm')['organic_results'] ?? []);

        return array_values(array_filter(array_map(fn ($r) => self::fromGoogle($platform, (array) $r), $results)));
    }

    public static function fromYouTube(array $v): ?array
    {
        $link = (string) ($v['link'] ?? '');
        parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
        $id = (string) ($q['v'] ?? (preg_match('~/shorts/([A-Za-z0-9_-]{6,})~', $link, $m) ? $m[1] : ''));
        $title = trim((string) ($v['title'] ?? ''));
        if ($id === '' || $title === '') {
            return null;
        }

        return [
            'external_id' => Str::limit($id, 80, ''), 'url' => 'https://www.youtube.com/watch?v='.$id, 'title' => Str::limit($title, 300, ''),
            'channel' => isset($v['channel']['name']) ? Str::limit((string) $v['channel']['name'], 200, '') : null,
            'channel_url' => isset($v['channel']['link']) ? Str::limit((string) $v['channel']['link'], 300, '') : null,
            'snippet' => isset($v['description']) ? Str::limit((string) $v['description'], 1000, '') : null,
            'published_at' => self::publishedAt($v['published_date'] ?? null),
            'views' => isset($v['views']) && is_numeric($v['views']) ? (int) $v['views'] : null,
        ];
    }

    /** A Google result that is one TikTok video or Instagram Reel (profiles, tags and search pages are not). */
    public static function fromGoogle(string $platform, array $r): ?array
    {
        $link = (string) ($r['link'] ?? '');
        $title = trim((string) ($r['title'] ?? ''));
        if ($title === '') {
            return null;
        }
        if ($platform === 'tiktok' && preg_match('~tiktok\.com/@([A-Za-z0-9._]{2,30})/video/(\d{6,})~', $link, $m)) {
            [$id, $url, $channel, $channelUrl] = [$m[2], 'https://www.tiktok.com/@'.$m[1].'/video/'.$m[2], '@'.$m[1], 'https://www.tiktok.com/@'.$m[1]];
        } elseif ($platform === 'instagram' && preg_match('~instagram\.com/(?:[A-Za-z0-9._]+/)?(?:reel|reels)/([A-Za-z0-9_-]{5,})~', $link, $m)) {
            [$id, $url, $channel, $channelUrl] = [$m[1], 'https://www.instagram.com/reel/'.$m[1].'/', null, null];
        } else {
            return null;
        }

        return [
            'external_id' => $id, 'url' => $url, 'title' => Str::limit(WebSearchSource::cleanTitle($title, null), 300, ''), 'channel' => $channel, 'channel_url' => $channelUrl,
            'snippet' => isset($r['snippet']) ? Str::limit((string) $r['snippet'], 1000, '') : null,
            'published_at' => self::publishedAt($r['date'] ?? null), 'views' => null,
        ];
    }

    /** "3 days ago", "Streamed 2 weeks ago", "Dec 5, 2026" → a date; null when it can't be read. */
    public static function publishedAt(mixed $text): ?CarbonImmutable
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        if (preg_match('/(\d+)\s+(minute|hour|day|week|month|year)s?\s+ago/i', $text, $m)) {
            return CarbonImmutable::now()->sub((int) $m[1], strtolower($m[2]));
        }
        $date = rescue(fn () => CarbonImmutable::parse($text), null, false);

        return $date && $date->isPast() && $date->year > 2005 ? $date : null;
    }

    /**
     * 0–100 for a comment:
     *   fresh  ≤ 40  the first days are when a video is watched and its comments are read
     *   topic  ≤ 35  the keyword is in the title or description
     *   reach  ≤ 25  enough viewers to matter, not so many that a new comment is buried
     */
    public static function score(CommentOpportunity $o): void
    {
        $o->score = self::rate($o)[0];
    }

    /**
     * The score and why, in the reader's language (so the reasons are worked out when shown, not stored), as things
     * stood when the video was found.
     *
     * @return array{0: int, 1: string[]}
     */
    public static function rate(CommentOpportunity $o): array
    {
        $reasons = [];
        $days = $o->published_at ? (int) $o->published_at->diffInDays($o->created_at ?? now(), true) : null;
        [$fresh, $why] = match (true) {
            $days === null => [10, __('发布时间未知')],
            $days <= 2 => [40, __('刚发布（2 天内），评论最容易被看到')],
            $days <= 7 => [30, __('本周发布')],
            $days <= 30 => [15, __('本月发布')],
            default => [5, __('发布超过一个月')],
        };
        $reasons[] = $why;

        $cover = MarketFit::covers($o->keyword, mb_strtolower($o->title.' '.$o->snippet));
        $topic = $cover >= 1 ? 35 : ($cover > 0 ? 22 : 8);
        $reasons[] = $cover > 0 ? __('标题或简介和「:kw」相关', ['kw' => $o->keyword]) : __('标题里没有直接提到「:kw」', ['kw' => $o->keyword]);

        $v = $o->views;
        [$reach, $why] = match (true) {
            $v === null => [10, null],
            $v < 1000 => [8, __('观看还不多')],
            $v < 100000 => [25, __('观看量适中，评论不会被淹没')],
            $v < 1000000 => [18, __('观看量大，评论竞争多')],
            default => [10, __('超大流量视频，新评论很难排到前面')],
        };
        if ($why) {
            $reasons[] = $why;
        }

        return [min(100, $fresh + $topic + $reach), $reasons];
    }

    /** A draft for one video, asked for by a person (so it is written even when Claude thinks the video is a weak fit). */
    public function draft(Store $store, CommentOpportunity $o): CommentOpportunity
    {
        if (! LeadAi::ready($store)) {
            throw new RuntimeException(__('还没有配置 AI（Claude API Key），可以自己写评论'));
        }
        if (! $this->write($store, [$o], force: true)) {
            throw new RuntimeException(__('AI 没有写出评论，请重试或自己写'));
        }

        return $o;
    }

    /**
     * One Claude call for a batch of videos: is a comment from this brand welcome there, and what would it say.
     *
     * @param  CommentOpportunity[]  $items
     * @return int drafts written
     */
    private function write(Store $store, array $items, bool $force = false): int
    {
        $kit = BrandKit::for($store)->all();
        $videos = json_encode(array_map(fn (CommentOpportunity $o) => ['id' => $o->id, 'platform' => $o->platform, 'title' => $o->title, 'channel' => $o->channel,
            'description' => Str::limit((string) $o->snippet, 500, ''), 'topic' => $o->keyword], $items), JSON_UNESCAPED_UNICODE);
        $always = $force ? 'Write a comment for every video; set "worth" to false only as a warning that it is a weak fit.' : 'Set "worth" to false, with an empty comment, when the video is off topic, is an ad for another brand, or a brand comment would be unwelcome (grief, news, politics, children).';
        $prompt = <<<TXT
        You help the online store "{$store->name}" (positioning: {$kit['positioning']}, voice: {$kit['voice']}) take part in conversations under videos about what it sells.
        A person at the store will post each comment by hand from the store's own account, so every comment is openly from the brand.

        Videos (JSON): {$videos}

        For each video write one comment in the language of the video's title. {$always}
        Rules for a comment:
        - It must be worth reading on its own: answer the question the video raises, add a practical tip, or respond to something specific in the title or description.
        - Speak as the brand ("we"), never as a customer or a neutral viewer, and never claim to have bought, used or tested something.
        - No links, no email, phone, WhatsApp or other contact details, no discount codes, no "check our profile" or "DM us", no hashtags.
        - Mention what the store makes at most once and only where it fits the sentence; a comment with no mention at all is fine.
        - Nothing invented about the store, the video or its creator; no criticism of the creator or of other brands.
        - 15 to 45 words, conversational, at most one emoji.
        Also give "reason_zh" (one short Simplified Chinese sentence: why it is or isn't worth commenting) and "comment_zh" (Simplified Chinese translation of the comment).
        TXT;
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['items'], 'properties' => ['items' => ['type' => 'array', 'items' => [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['id', 'worth', 'reason_zh', 'comment', 'comment_zh'],
            'properties' => ['id' => ['type' => 'integer'], 'worth' => ['type' => 'boolean'], 'reason_zh' => ['type' => 'string'], 'comment' => ['type' => 'string'], 'comment_zh' => ['type' => 'string']],
        ]]]];
        $answer = $this->ai->json($store, $prompt, $schema, 'low', 400 + 500 * count($items), [], AiModels::for($store, 'routine'), 'comments');

        $byId = collect($items)->keyBy('id');
        $n = 0;
        foreach ((array) ($answer['items'] ?? []) as $a) {
            $o = $byId[(int) ($a['id'] ?? 0)] ?? null;
            if (! $o) {
                continue;
            }
            $comment = self::clean((string) ($a['comment'] ?? ''));
            $reason = trim((string) ($a['reason_zh'] ?? ''));
            $worth = (bool) ($a['worth'] ?? false);
            $o->forceFill([
                'score_reasons' => $reason !== '' ? ['AI：'.Str::limit($reason, 120, '')] : $o->score_reasons,   // only the AI's note is stored
                'score' => $worth ? $o->score : min($o->score, 30),   // a weak fit drops down the list
                'draft' => $comment !== '' ? $comment : $o->draft,
                'draft_zh' => $comment !== '' ? (trim((string) ($a['comment_zh'] ?? '')) ?: null) : $o->draft_zh,
            ])->save();
            $n += $comment !== '' ? 1 : 0;
        }

        return $n;
    }

    /** What the rules forbid is also taken out here: a link or an address in a comment is what gets it hidden. */
    public static function clean(string $comment): string
    {
        $c = preg_replace('~(https?://|www\.)\S+~iu', '', $comment);
        $c = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/u', '', $c);

        return trim(preg_replace('/[ \t]{2,}/', ' ', $c));
    }

    /** The video's author as a creator to collaborate with (达人合作); null when the video doesn't say who made it. */
    public function toCreator(Store $store, CommentOpportunity $o): ?Creator
    {
        if (! $o->channel_url || ! in_array($o->platform, WebSearchSource::CREATOR_CHANNELS, true)) {
            return null;
        }
        $profile = WebSearchSource::profile($o->platform, $o->channel_url);
        if (! $profile) {
            return null;
        }
        [$url, $handle] = $profile;
        $c = Creator::withoutGlobalScope('store')->firstOrNew(['store_id' => $store->id, 'platform' => $o->platform, 'handle' => mb_strtolower($handle)]);
        if (! $c->exists) {
            $c->forceFill(['url' => $url, 'name' => ltrim((string) $o->channel, '@') ?: $handle, 'country' => $o->country, 'niche' => $o->keyword, 'status' => 'new']);
            app(Creators::class)->score($c);
            $c->save();
        }

        return $c;
    }
}
