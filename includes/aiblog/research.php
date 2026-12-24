<?php
/**
 * AI Blog Automation — topic research from configured RSS/Atom feeds.
 *
 * Only real, fetched items are used: each candidate has a title, URL and
 * publication date taken from the feed itself. Candidates older than the
 * configured age, already covered (topic history or existing blog titles),
 * or whose URL does not answer with HTTP 200 are dropped. The generator is
 * later restricted to citing these verified URLs only.
 */

function aiblog_norm_title(string $t): string
{
    $t = mb_strtolower(html_entity_decode($t, ENT_QUOTES, 'UTF-8'));
    $t = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $t);
    return trim(preg_replace('/\s+/', ' ', $t));
}

function aiblog_tokens(string $t): array
{
    static $stop = ['the','a','an','and','or','of','to','in','on','for','with','is','are','how','why','what','new','your','at','by','as','from','that','this','its','it'];
    $w = array_filter(explode(' ', aiblog_norm_title($t)), static fn($x) => mb_strlen($x) > 2 && !in_array($x, $stop, true));
    return array_values(array_unique($w));
}

function aiblog_similarity(string $a, string $b): float
{
    $x = aiblog_tokens($a);
    $y = aiblog_tokens($b);
    if (!$x || !$y) {
        return 0.0;
    }
    return count(array_intersect($x, $y)) / count(array_unique(array_merge($x, $y)));
}

/** Parse RSS 2.0 / Atom XML into [['title','url','date'(ts),'summary']]. */
function aiblog_parse_feed(string $xml): array
{
    $items = [];
    $prev = libxml_use_internal_errors(true);
    $sx = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (!$sx) {
        return [];
    }
    $nodes = [];
    if (isset($sx->channel->item)) {
        foreach ($sx->channel->item as $i) {
            $nodes[] = $i;
        }
    } elseif (isset($sx->item)) {            // RSS 1.0 / RDF
        foreach ($sx->item as $i) {
            $nodes[] = $i;
        }
    } elseif (isset($sx->entry)) {
        foreach ($sx->entry as $i) {
            $nodes[] = $i;
        }
    }
    foreach ($nodes as $n) {
        $title = trim((string) $n->title);
        $url = trim((string) $n->link);
        if ($url === '' && isset($n->link)) {
            foreach ($n->link as $l) {
                $rel = (string) ($l['rel'] ?? 'alternate');
                if ($rel === 'alternate' && (string) $l['href'] !== '') {
                    $url = (string) $l['href'];
                    break;
                }
            }
        }
        $dateStr = (string) ($n->pubDate ?? $n->published ?? $n->updated ?? '');
        if ($dateStr === '') {
            $dc = $n->children('http://purl.org/dc/elements/1.1/');
            $dateStr = (string) ($dc->date ?? '');
        }
        $ts = $dateStr !== '' ? strtotime($dateStr) : false;
        $sum = (string) ($n->description ?? $n->summary ?? '');
        if ($sum === '') {
            $enc = $n->children('http://purl.org/rss/1.0/modules/content/');
            $sum = (string) ($enc->encoded ?? '');
        }
        $sum = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($sum), ENT_QUOTES, 'UTF-8')));
        if ($title === '' || !preg_match('#^https?://#i', $url) || !$ts) {
            continue;   // no verifiable date => never used
        }
        $items[] = ['title' => $title, 'url' => $url, 'date' => $ts, 'summary' => mb_substr($sum, 0, 600)];
    }
    return $items;
}

function aiblog_is_safe_public_url(string $url): bool
{
    $p = parse_url($url);
    if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host'])) {
        return false;
    }
    $host = $p['host'];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }
    return $host !== 'localhost' && !str_ends_with($host, '.local') && !str_ends_with($host, '.internal');
}

/** HTTP GET following up to 4 redirects; returns [status, body, finalUrl]. */
function aiblog_fetch(string $url, int $timeout = 20): array
{
    $final = $url;
    for ($i = 0; $i < 5; $i++) {
        if (!aiblog_is_safe_public_url($final)) {
            return [0, 'blocked url', $final];
        }
        if (!empty($GLOBALS['EP_AIBLOG_HTTP']) && is_callable($GLOBALS['EP_AIBLOG_HTTP'])) {
            [$st, $body] = ($GLOBALS['EP_AIBLOG_HTTP'])('GET', $final, ['User-Agent: EduPortalBlogBot/1.0'], null, $timeout);
            return [$st, $body, $final];
        }
        $ch = curl_init($final);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; EduPortalBlogBot/1.0; +https://eduportal.pk)',
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xml,application/rss+xml,*/*'],
        ]);
        $resp = curl_exec($ch);
        $st = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        if ($resp === false) {
            return [0, 'transport error', $final];
        }
        $head = substr($resp, 0, $hs);
        $body = substr($resp, $hs, 2000000);
        if ($st >= 300 && $st < 400 && preg_match('/^location:\s*(\S+)/mi', $head, $mm)) {
            $loc = $mm[1];
            if (!preg_match('#^https?://#i', $loc)) {
                $b = parse_url($final);
                $loc = $b['scheme'] . '://' . $b['host'] . (str_starts_with($loc, '/') ? '' : '/') . $loc;
            }
            $final = $loc;
            continue;
        }
        return [$st, $body, $final];
    }
    return [0, 'too many redirects', $final];
}

/** Visible text excerpt of an article page, for grounding the generator. */
function aiblog_page_excerpt(string $html, int $max = 3500): string
{
    $html = preg_replace('#<(script|style|nav|header|footer|aside|form|noscript)\b[^>]*>.*?</\1>#is', ' ', $html);
    if (preg_match('#<article\b[^>]*>(.*?)</article>#is', $html, $m)) {
        $html = $m[1];
    }
    $txt = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
    return mb_substr($txt, 0, $max);
}

/** Titles already covered: topic history + existing blogs. */
function aiblog_known_titles(): array
{
    global $m;
    $t = [];
    foreach ($m->rawQuery('SELECT topic FROM ep_ai_blog_topic_history') ?: [] as $r) {
        $t[] = (string) $r['topic'];
    }
    foreach ($m->rawQuery('SELECT title FROM ep_blogs') ?: [] as $r) {
        $t[] = (string) $r['title'];
    }
    return $t;
}

function aiblog_is_duplicate_topic(string $topic, string $url, ?array $known = null): bool
{
    global $m;
    $known ??= aiblog_known_titles();
    if ($m->rawQuery('SELECT id FROM ep_ai_blog_topic_history WHERE source_hash = ? OR topic_hash = ? LIMIT 1', [sha1($url), sha1(aiblog_norm_title($topic))])) {
        return true;
    }
    foreach ($known as $k) {
        if (aiblog_similarity($topic, $k) >= 0.6) {
            return true;
        }
    }
    return false;
}

/**
 * Find a verified, fresh, non-duplicate topic.
 *
 * @param string[] $categories wanted categories (feeds are not categorised, so
 *        the category is chosen by keyword match, else rotated by week)
 * @return array{topic:string,url:string,date:int,summary:string,excerpt:string,category:string,sources:array}
 * @throws RuntimeException when nothing qualifies
 */
function aiblog_research(array $categories, ?int $jobId = null): array
{
    $feeds = array_values(array_filter(array_map('trim', preg_split('/\R/', aiblog_setting('feed_urls')))));
    $maxAge = max(1, (int) aiblog_setting('max_source_age_days')) * 86400;
    $now = time();
    $known = aiblog_known_titles();
    $cands = [];
    $feedErrors = [];
    foreach ($feeds as $f) {
        [$st, $body] = aiblog_fetch($f, 25);
        if ($st !== 200) {
            $feedErrors[] = $f . ' (HTTP ' . $st . ')';
            continue;
        }
        foreach (aiblog_parse_feed($body) as $it) {
            if ($it['date'] > $now + 3600 || $now - $it['date'] > $maxAge) {
                continue;
            }
            $it['feed'] = $f;
            $cands[] = $it;
        }
    }
    if (!$cands) {
        throw new RuntimeException('Research found no recent items. Feed problems: ' . ($feedErrors ? implode('; ', $feedErrors) : 'none') . '.');
    }
    // Score by keyword relevance to the target topics; prefer newest.
    $kw = ['ai', 'artificial', 'intelligence', 'machine learning', 'education', 'edtech', 'school', 'student', 'learning', 'teacher', 'saas', 'cloud', 'security', 'cyber', 'automation', 'software', 'digital', 'data', 'privacy', 'app'];
    foreach ($cands as &$c) {
        $hay = ' ' . aiblog_norm_title($c['title'] . ' ' . $c['summary']) . ' ';
        $s = 0;
        foreach ($kw as $k) {
            if (str_contains($hay, ' ' . $k . ' ') || (strlen($k) > 4 && str_contains($hay, $k))) {
                $s++;
            }
        }
        $c['score'] = $s + ($c['date'] - ($now - $maxAge)) / $maxAge;
    }
    unset($c);
    usort($cands, static fn($a, $b) => $b['score'] <=> $a['score']);

    $picked = [];
    foreach ($cands as $c) {
        if (aiblog_is_duplicate_topic($c['title'], $c['url'], $known)) {
            continue;
        }
        [$st, $page, $final] = aiblog_fetch($c['url'], 25);
        if ($st !== 200) {
            continue;                     // broken / blocked source => not citable
        }
        $c['url'] = $final;
        $c['excerpt'] = aiblog_page_excerpt($page);
        if (mb_strlen($c['excerpt']) < 400 && mb_strlen($c['summary']) < 150) {
            continue;                     // too little verifiable text to ground an article
        }
        $picked[] = $c;
        if (count($picked) >= 3) {
            break;
        }
    }
    if (!$picked) {
        throw new RuntimeException('Research found items, but none were new, reachable and verifiable.');
    }
    $lead = $picked[0];
    $lead['category'] = aiblog_pick_category($lead['title'] . ' ' . $lead['summary'], $categories);
    $lead['sources'] = array_map(static fn($p) => ['title' => $p['title'], 'url' => $p['url'], 'date' => date('Y-m-d', $p['date']), 'excerpt' => $p['excerpt'] !== '' ? $p['excerpt'] : $p['summary']], $picked);
    $lead['topic'] = $lead['title'];
    return $lead;
}

function aiblog_pick_category(string $text, array $categories): string
{
    $categories = array_values(array_filter(array_map('trim', $categories)));
    if (!$categories) {
        return 'Education Technology';
    }
    $map = [
        'Artificial Intelligence' => ['ai ', 'artificial', 'llm', 'gpt', 'generative'],
        'Machine Learning' => ['machine learning', 'model', 'neural', 'training'],
        'Education Technology' => ['edtech', 'education', 'classroom', 'student', 'teacher', 'learning'],
        'School Management Software' => ['school', 'erp', 'administrator', 'attendance'],
        'SaaS Technologies' => ['saas', 'subscription', 'platform'],
        'Software Development' => ['developer', 'code', 'software', 'api', 'open source'],
        'Automation' => ['automation', 'automate', 'workflow', 'agent'],
        'Cybersecurity' => ['security', 'cyber', 'breach', 'ransomware', 'vulnerab', 'privacy'],
        'Cloud Computing' => ['cloud', 'aws', 'azure', 'infrastructure', 'serverless'],
        'Digital Transformation' => ['digital', 'transformation', 'moderniz'],
    ];
    $hay = ' ' . mb_strtolower($text) . ' ';
    $best = null;
    $bestScore = 0;
    foreach ($categories as $cat) {
        $s = 0;
        foreach ($map[$cat] ?? [mb_strtolower($cat)] as $k) {
            $s += substr_count($hay, $k);
        }
        if ($s > $bestScore) {
            $best = $cat;
            $bestScore = $s;
        }
    }
    if ($best !== null) {
        return $best;
    }
    return $categories[((int) date('W')) % count($categories)];
}
