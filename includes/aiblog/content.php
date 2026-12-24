<?php
/**
 * AI Blog Automation — article prompt, parsing, validation, SEO, image, publishing.
 */

require_once __DIR__ . '/editorial.php';
require_once __DIR__ . '/visual.php';

/** Internal EduPortal pages the article may link to (path => label). */
function aiblog_internal_pages(): array
{
    $pages = [
        'features.php' => 'EduPortal features overview',
        'pricing.php' => 'EduPortal pricing',
        'contact.php' => 'Contact EduPortal',
        'about.php' => 'About EduPortal',
        'blog.php' => 'EduPortal blog',
    ];
    foreach (ep_feature_pages() as $script => $slug) {
        $pages['features/' . $slug] = ucwords(str_replace('-', ' ', $slug)) . ' module';
    }
    return $pages;
}

function aiblog_system_prompt(): string
{
    return <<<'TXT'
You are a senior technology editor writing for EduPortal (eduportal.pk), school management software (ERP) used by schools in Pakistan. Your readers are school owners, administrators, teachers and education professionals.

Rules you must follow:
- Write original, genuinely useful, plain professional English. No hype, no filler, no keyword stuffing, no repetitive phrasing.
- Base every factual claim ONLY on the SOURCE MATERIAL supplied. Do not invent statistics, quotes, dates, product names or URLs. If a number is not in the source material, do not state one.
- External links: use ONLY the exact URLs listed under SOURCES. Never invent or alter a URL.
- Internal links: use ONLY the paths listed under INTERNAL PAGES, as relative links like <a href="/features/fee-management">…</a>. Include at least 2 and at most 5.
- Practical examples must be framed as illustrative scenarios, not as real events.
- Return ONLY one JSON object, no markdown fences, no commentary.
TXT;
}

function aiblog_user_prompt(array $topic, array $internal, int $min, int $max, string $category): string
{
    $src = '';
    foreach ($topic['sources'] as $i => $s) {
        $src .= "\n[" . ($i + 1) . "] " . $s['title'] . " (published " . $s['date'] . ")\nURL: " . $s['url'] . "\nEXCERPT: " . $s['excerpt'] . "\n";
    }
    $links = '';
    foreach ($internal as $path => $label) {
        $links .= "- /" . $path . " — " . $label . "\n";
    }
    $target = (int) round(($min + $max) / 2);
    return <<<TXT
Write one blog article for the EduPortal blog.

CATEGORY: {$category}
LEAD TOPIC: {$topic['topic']}

SOURCES (the only external URLs you may link to):{$src}

INTERNAL PAGES:
{$links}

Requirements:
- Body length {$min}-{$max} words (aim for about {$target}) — count the words of the HTML text.
- Angle: what this development means for schools / education technology, in practical terms.
- Structure in HTML (no <h1>; the page title is the H1): an engaging introduction paragraph, several <h2> sections with <h3> sub-sections where useful, practical examples, a <h2>Conclusion</h2>, then <h2>Frequently Asked Questions</h2> with 4-5 questions as <h3> followed by <p> answers, then <h2>Sources</h2> with a <ul> of <a href="…" rel="noopener nofollow" target="_blank"> links to the sources you actually used (exact URLs above).
- Allowed tags only: h2 h3 p ul ol li a strong em blockquote table thead tbody tr th td.

Return JSON with exactly these keys:
{
 "title": "SEO-friendly article title (max 70 chars)",
 "seo_title": "max 60 chars, includes the focus keyword",
 "meta_description": "130-155 chars, compelling, includes the focus keyword",
 "focus_keyword": "2-4 words",
 "secondary_keywords": ["3 to 6 phrases"],
 "slug": "lowercase-hyphenated-slug, max 70 chars",
 "excerpt": "1-2 sentence card summary, max 200 chars",
 "image_alt": "descriptive alt text for the featured image, max 120 chars",
 "image_prompt": "a prompt for a clean, professional, abstract technology illustration related to the topic, no text, no logos, no real people",
 "content_html": "the article body HTML"
}
TXT;
}

/** Extract a JSON object from model output (tolerates fences/preamble). */
function aiblog_parse_json(string $text): array
{
    $text = trim($text);
    $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text);
    $d = json_decode($text, true);
    if (!is_array($d)) {
        $a = strpos($text, '{');
        $b = strrpos($text, '}');
        if ($a !== false && $b !== false && $b > $a) {
            $d = json_decode(substr($text, $a, $b - $a + 1), true);
        }
    }
    if (!is_array($d)) {
        throw new RuntimeException('Model did not return valid JSON.');
    }
    return $d;
}

function aiblog_word_count(string $html): int
{
    $t = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace(['</p>', '</li>', '</h2>', '</h3>'], ' ', $html)), ENT_QUOTES, 'UTF-8')));
    return $t === '' ? 0 : count(preg_split('/\s+/u', $t));
}

/** Allowlist sanitiser: keeps structural tags, rewrites anchors safely. */
function aiblog_sanitize_html(string $html): string
{
    $html = preg_replace('#<(script|style|iframe|object|embed|form|svg)\b.*?</\1>#is', '', $html);
    $html = preg_replace('#<h1\b([^>]*)>(.*?)</h1>#is', '<h2>$2</h2>', $html);
    $allowed = '<h2><h3><h4><p><ul><ol><li><a><strong><em><blockquote><table><thead><tbody><tr><th><td><br>';
    $html = strip_tags($html, $allowed);
    // strip every attribute except a safe href/rel/target on anchors
    $html = preg_replace_callback('#<(\w+)([^>]*)>#', static function ($m) {
        $tag = strtolower($m[1]);
        if ($tag !== 'a') {
            return '<' . $tag . '>';
        }
        $href = '';
        if (preg_match('#href\s*=\s*"([^"]*)"#i', $m[2], $h) || preg_match("#href\\s*=\\s*'([^']*)'#i", $m[2], $h)) {
            $href = trim(html_entity_decode($h[1]));
        }
        if (!preg_match('#^(https?://|/)#i', $href)) {
            return '<a>';
        }
        $ext = preg_match('#^https?://#i', $href) && !preg_match('#^https?://(www\.)?eduportal\.pk#i', $href);
        return '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '"' . ($ext ? ' rel="noopener nofollow" target="_blank"' : '') . '>';
    }, $html);
    $html = preg_replace('#<(p|h2|h3|li)>\s*</\1>#i', '', $html);
    return trim($html);
}

/**
 * Validate a generated article. Returns the cleaned article array.
 *
 * @throws RuntimeException describing the first failed check
 */
function aiblog_validate_article(array $a, array $topic, int $min, int $max): array
{
    foreach (['title', 'seo_title', 'meta_description', 'focus_keyword', 'slug', 'excerpt', 'image_alt', 'content_html'] as $k) {
        if (!isset($a[$k]) || !is_string($a[$k]) || trim($a[$k]) === '') {
            throw new RuntimeException('Generated article is missing "' . $k . '".');
        }
    }
    $a['title'] = trim(strip_tags($a['title']));
    $a['seo_title'] = mb_substr(trim(strip_tags($a['seo_title'])), 0, 60);
    $a['meta_description'] = mb_substr(trim(strip_tags($a['meta_description'])), 0, 158);
    $a['excerpt'] = mb_substr(trim(strip_tags($a['excerpt'])), 0, 300);
    $a['image_alt'] = mb_substr(trim(strip_tags($a['image_alt'])), 0, 125);
    $a['secondary_keywords'] = array_slice(array_values(array_filter(array_map(static fn($x) => trim(strip_tags((string) $x)), (array) ($a['secondary_keywords'] ?? [])))), 0, 6);
    $a['content_html'] = aiblog_sanitize_html($a['content_html']);
    $html = $a['content_html'];

    if (mb_strlen($a['title']) < 15) {
        throw new RuntimeException('Title too short.');
    }
    if (mb_strlen($a['meta_description']) < 70) {
        throw new RuntimeException('Meta description too short.');
    }
    $words = aiblog_word_count($html);
    // 8% tolerance either side; models rarely hit counts exactly.
    if ($words < (int) floor($min * 0.92) || $words > (int) ceil($max * 1.08)) {
        throw new RuntimeException("Word count {$words} is outside {$min}-{$max}.");
    }
    $bodyH2 = array_filter(array_map(static fn($t) => trim(strip_tags($t)), preg_match_all('#<h2[^>]*>(.*?)</h2>#is', $html, $h2m) ? $h2m[1] : []), static fn($t) => !preg_match('/^(sources?|references)$/i', $t));
    if (count($bodyH2) < 3) {
        throw new RuntimeException('Article needs at least 3 H2 sections.');
    }
    if (!preg_match('#<h2[^>]*>\s*(sources?|references)\s*</h2>#i', $html)) {
        throw new RuntimeException('Missing Sources section.');
    }
    if (aiblog_closing_heading($html) === '' || preg_match('/^(introduction|overview)$/i', aiblog_closing_heading($html))) {
        throw new RuntimeException('Missing a meaningful closing section before Sources.');
    }
    // Links: externals must be exactly one of the verified sources; internals must exist.
    $allowedExt = array_map(static fn($s) => rtrim($s['url'], '/'), $topic['sources']);
    $internal = aiblog_internal_pages();
    $extUsed = 0;
    $intUsed = 0;
    $html = preg_replace_callback('#<a href="([^"]*)"[^>]*>(.*?)</a>#is', static function ($m) use ($allowedExt, $internal, &$extUsed, &$intUsed) {
        $href = html_entity_decode($m[1]);
        if (preg_match('#^https?://#i', $href)) {
            if (in_array(rtrim($href, '/'), $allowedExt, true)) {
                $extUsed++;
                return $m[0];
            }
            return $m[2];                          // unverified external link => plain text
        }
        $path = trim(parse_url($href, PHP_URL_PATH) ?? '', '/');
        if (isset($internal[$path])) {
            $intUsed++;
            return $m[0];
        }
        return $m[2];
    }, $html);
    $html = preg_replace('#<a>(.*?)</a>#is', '$1', $html);
    if ($extUsed < 1) {
        throw new RuntimeException('Article does not cite any verified source.');
    }
    if ($intUsed < 2) {
        throw new RuntimeException('Article has fewer than 2 valid internal links.');
    }
    $a['content_html'] = $html;
    $a['word_count'] = aiblog_word_count($html);

    $slug = cms_slugify($a['slug'] !== '' ? $a['slug'] : $a['title']);
    $a['slug'] = mb_substr($slug, 0, 70);
    if ($a['slug'] === '') {
        throw new RuntimeException('Could not derive a slug.');
    }
    // duplicate-content check against existing posts' titles
    foreach (aiblog_known_titles() as $k) {
        if (aiblog_similarity($a['title'], $k) >= 0.8) {
            throw new RuntimeException('Title is too similar to an existing article: ' . $k);
        }
    }
    return $a;
}

function aiblog_unique_slug(string $slug): string
{
    global $m;
    $base = $slug;
    $n = 2;
    while ($m->rawQuery('SELECT id FROM ep_blogs WHERE slug = ? LIMIT 1', [$slug])) {
        $slug = mb_substr($base, 0, 64) . '-' . $n++;
    }
    return $slug;
}

/* ------------------------------------------------------------------ images */

/**
 * Save raw image bytes as 1200x630 featured + 600x400 card JPEG (+ WebP twins,
 * which the site's .htaccess serves when present). Returns relative paths.
 *
 * @return array{featured:string,card:string}
 */
function aiblog_save_images(string $bytes, string $slug, string $brandLabel = '', ?array $direction = null, string $category = '', ?array &$composition = null): array
{
    if (!extension_loaded('gd')) {
        throw new RuntimeException('GD extension is not available.');
    }
    $src = @imagecreatefromstring($bytes);
    if (!$src) {
        throw new RuntimeException('Image data could not be decoded.');
    }
    $dir = dirname(__DIR__, 2) . '/assets/blog-thumbnail';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new RuntimeException('Cannot create assets/blog-thumbnail.');
    }
    $stamp = date('YmdHis');
    $out = [];
    foreach (['featured' => [1200, 630, ''], 'card' => [600, 400, '-card']] as $key => [$w, $h, $suffix]) {
        $sw = imagesx($src);
        $sh = imagesy($src);
        $scale = max($w / $sw, $h / $sh);                 // cover-crop
        $cw = (int) round($w / $scale);
        $ch = (int) round($h / $scale);
        $dst = imagecreatetruecolor($w, $h);
        imagecopyresampled($dst, $src, 0, 0, (int) (($sw - $cw) / 2), (int) (($sh - $ch) / 2), $w, $h, $cw, $ch);
        // branded composition (headline / category chip / real logo) — only when an art direction is supplied
        if ($direction !== null && aiblog_setting('image_overlay') === '1') {
            $composition[$key] = aiblog_compose_brand($dst, $w, $h, $direction, $category, $key === 'featured');
        }
        // thin brand bar (EduPortal orange) for consistent branding
        $orange = imagecolorallocate($dst, 245, 130, 32);
        imagefilledrectangle($dst, 0, $h - max(6, (int) ($h * 0.012)), $w, $h, $orange);
        $name = $slug . $suffix . '-' . $stamp;
        $jpg = $dir . '/' . $name . '.jpg';
        if (!imagejpeg($dst, $jpg, 88)) {
            throw new RuntimeException('Could not write image file.');
        }
        if (function_exists('imagewebp')) {
            @imagewebp($dst, $jpg . '.webp', 80);
        }
        imagedestroy($dst);
        $out[$key] = 'assets/blog-thumbnail/' . $name . '.jpg';
    }
    imagedestroy($src);
    return $out;
}

/** Prompt for the image model, built from THIS article's own title/keywords (never a generic banner prompt). */
function aiblog_image_prompt(array $article): string
{
    $title = (string) $article['title'];
    $kw = trim((string) ($article['focus_keyword'] ?? ''));
    $concept = trim((string) ($article['image_prompt'] ?? ''));
    // keep the model's concept only if it actually shares vocabulary with the article
    $own = aiblog_tokens($title . ' ' . $kw . ' ' . implode(' ', (array) ($article['secondary_keywords'] ?? [])));
    if ($concept === '' || mb_strlen($concept) < 25 || !array_intersect(aiblog_tokens($concept), $own)) {
        $concept = '';
    }
    return 'Create a clean, professional editorial illustration for a blog article titled "' . $title . '". '
        . ($kw !== '' ? 'Main subject: ' . $kw . '. ' : '')
        . 'Show concrete visual elements that directly represent this specific topic'
        . ($concept !== '' ? ': ' . mb_substr($concept, 0, 350) . '. ' : ' (infer them from the title). ')
        . 'Style: modern flat vector with soft depth, deep navy and white with warm orange (#F58220) accents, wide 3:2 composition, uncluttered, generous negative space. '
        . 'Do NOT include any text, letters, numbers, logos, watermarks or recognisable real people. '
        . 'Do NOT draw a generic school-management dashboard, software screenshot or stock classroom photo.';
}

/**
 * Neutral, category-based placeholder (drawn locally with GD — no text, no
 * copyrighted material). Used only when image generation FAILED; the job is
 * still recorded as image_status=failed.
 */
function aiblog_placeholder_png(string $category, string $title = ''): string
{
    $w = 1536; $h = 1024;
    $palettes = [
        'ai' => [[18, 32, 74], [66, 56, 160]], 'sec' => [[12, 38, 52], [14, 116, 144]], 'cloud' => [[16, 42, 92], [56, 142, 226]],
        'edu' => [[22, 52, 70], [28, 150, 120]], 'dev' => [[24, 26, 52], [96, 70, 190]], 'def' => [[22, 34, 66], [236, 120, 30]],
    ];
    $c = strtolower($category);
    $kind = preg_match('/artificial|machine|learning|ai/', $c) && !str_contains($c, 'education') ? 'ai'
        : (str_contains($c, 'cyber') ? 'sec' : (str_contains($c, 'cloud') ? 'cloud'
        : (preg_match('/educat|school/', $c) ? 'edu' : (preg_match('/software|saas|automat|digital/', $c) ? 'dev' : 'def'))));
    [$c1, $c2] = $palettes[$kind];
    $im = imagecreatetruecolor($w, $h);
    for ($y = 0; $y < $h; $y++) {
        $t = $y / $h;
        imageline($im, 0, $y, $w, $y, imagecolorallocate($im, (int) ($c1[0] + ($c2[0] - $c1[0]) * $t), (int) ($c1[1] + ($c2[1] - $c1[1]) * $t), (int) ($c1[2] + ($c2[2] - $c1[2]) * $t)));
    }
    imagealphablending($im, true);
    $soft = imagecolorallocatealpha($im, 255, 255, 255, 108);
    $line = imagecolorallocatealpha($im, 255, 255, 255, 70);
    $acc = imagecolorallocate($im, 245, 130, 32);
    $white = imagecolorallocate($im, 255, 255, 255);
    $seed = crc32($title . $category);
    mt_srand($seed);
    imagesetthickness($im, 4);
    $cx = (int) ($w / 2); $cy = (int) ($h / 2);
    switch ($kind) {
        case 'ai':                       // node network
            $pts = [];
            for ($i = 0; $i < 16; $i++) { $pts[] = [mt_rand(200, $w - 200), mt_rand(160, $h - 160)]; }
            foreach ($pts as $i => $p1) { foreach ($pts as $j => $p2) { if ($j > $i && hypot($p1[0] - $p2[0], $p1[1] - $p2[1]) < 380) { imageline($im, $p1[0], $p1[1], $p2[0], $p2[1], $line); } } }
            foreach ($pts as $i => $p1) { imagefilledellipse($im, $p1[0], $p1[1], $i % 4 === 0 ? 46 : 28, $i % 4 === 0 ? 46 : 28, $i % 4 === 0 ? $acc : $white); }
            break;
        case 'sec':                      // shield + keyhole
            $sh = [$cx, $cy - 260, $cx + 220, $cy - 180, $cx + 200, $cy + 60, $cx, $cy + 270, $cx - 200, $cy + 60, $cx - 220, $cy - 180];
            imagefilledpolygon($im, $sh, $soft);
            imagepolygon($im, $sh, $white);
            imagefilledellipse($im, $cx, $cy - 30, 110, 110, $acc);
            imagefilledpolygon($im, [$cx - 26, $cy, $cx + 26, $cy, $cx + 40, $cy + 130, $cx - 40, $cy + 130], $acc);
            break;
        case 'cloud':                    // cloud from circles + links
            foreach ([[-170, 40, 150], [-50, -40, 190], [100, -10, 170], [210, 50, 130], [20, 60, 170]] as [$dx, $dy, $r]) { imagefilledellipse($im, $cx + $dx, $cy + $dy - 40, $r * 2, $r * 2, $soft); }
            foreach ([-330, 0, 330] as $dx) { imageline($im, $cx + $dx, $cy + 130, $cx + $dx, $cy + 290, $line); imagefilledellipse($im, $cx + $dx, $cy + 300, 44, 44, $dx === 0 ? $acc : $white); }
            break;
        case 'edu':                      // open book + stars
            imagefilledpolygon($im, [$cx - 360, $cy - 140, $cx - 10, $cy - 80, $cx - 10, $cy + 220, $cx - 360, $cy + 160], $soft);
            imagefilledpolygon($im, [$cx + 360, $cy - 140, $cx + 10, $cy - 80, $cx + 10, $cy + 220, $cx + 360, $cy + 160], $soft);
            imagepolygon($im, [$cx - 360, $cy - 140, $cx - 10, $cy - 80, $cx - 10, $cy + 220, $cx - 360, $cy + 160], $white);
            imagepolygon($im, [$cx + 360, $cy - 140, $cx + 10, $cy - 80, $cx + 10, $cy + 220, $cx + 360, $cy + 160], $white);
            foreach ([[-260, -260], [0, -330], [260, -250]] as [$dx, $dy]) { imagefilledellipse($im, $cx + $dx, $cy + $dy, 30, 30, $acc); }
            break;
        case 'dev':                      // window + code brackets
            imagefilledrectangle($im, $cx - 380, $cy - 230, $cx + 380, $cy + 230, $soft);
            imagerectangle($im, $cx - 380, $cy - 230, $cx + 380, $cy + 230, $white);
            imageline($im, $cx - 380, $cy - 160, $cx + 380, $cy - 160, $line);
            foreach ([0, 1, 2] as $i) { imagefilledellipse($im, $cx - 340 + $i * 36, $cy - 195, 16, 16, $i === 0 ? $acc : $white); }
            imageline($im, $cx - 120, $cy - 60, $cx - 220, $cy + 20, $white); imageline($im, $cx - 220, $cy + 20, $cx - 120, $cy + 100, $white);
            imageline($im, $cx + 120, $cy - 60, $cx + 220, $cy + 20, $white); imageline($im, $cx + 220, $cy + 20, $cx + 120, $cy + 100, $white);
            imageline($im, $cx + 30, $cy - 80, $cx - 30, $cy + 120, $acc);
            break;
        default:
            foreach ([[-260, 0, 200], [0, 0, 260], [260, 0, 200]] as [$dx, $dy, $r]) { imageellipse($im, $cx + $dx, $cy + $dy, $r * 2, $r * 2, $white); }
            imagefilledellipse($im, $cx, $cy, 70, 70, $acc);
    }
    ob_start();
    imagepng($im);
    $png = (string) ob_get_clean();
    imagedestroy($im);
    return $png;
}

/** Check saved image files: exist, JPEG, exact dimensions. Returns error text or null. */
function aiblog_verify_image_files(array $paths): ?string
{
    $root = dirname(__DIR__, 2) . '/';
    foreach (['featured' => [1200, 630], 'card' => [600, 400]] as $k => [$w, $h]) {
        $rel = (string) ($paths[$k] ?? '');
        if ($rel === '' || !is_file($root . $rel)) {
            return "$k image file missing on disk ($rel)";
        }
        $info = @getimagesize($root . $rel);
        if (!$info || $info[2] !== IMAGETYPE_JPEG) {
            return "$k image is not a valid JPEG";
        }
        if ($info[0] !== $w || $info[1] !== $h) {
            return "$k image is {$info[0]}x{$info[1]}, expected {$w}x{$h}";
        }
        if (filesize($root . $rel) < 4000) {
            return "$k image file is suspiciously small";
        }
    }
    return null;
}

/**
 * Generate the featured image for THIS article.
 *
 * status 'ok'     — the configured image API produced it AND the saved files verified.
 * status 'failed' — generation or verification failed; a neutral category placeholder is used,
 *                   the error is returned and logged. Never reported as success.
 *
 * With an art direction the artwork is generated from it (style A-E), reviewed
 * (vision review when enabled; one corrective regeneration when it scores low),
 * then composed with headline / category chip / logo and verified.
 *
 * @return array{paths:array{featured:string,card:string},status:string,provider:?string,model:?string,error:?string,alt:string,score:?float,review:?array,checks:?array,direction:array,composition:array,attempts:int}
 */
function aiblog_make_image(array $article, ?int $jobId, string $category = '', ?array $direction = null): array
{
    $prov = aiblog_setting('image_provider');
    $alt = mb_substr(trim((string) ($article['image_alt'] ?? '')), 0, 125);
    if ($alt === '' || count(array_intersect(aiblog_tokens($alt), aiblog_tokens($article['title'] . ' ' . ($article['focus_keyword'] ?? '')))) < 1) {
        $alt = mb_substr($article['title'] . ' — illustration', 0, 125);
    }
    $direction = $direction ?? aiblog_art_direction_fallback($article, $category);
    $article['image_alt'] = $alt;
    $r = ['paths' => ['featured' => '', 'card' => ''], 'status' => 'failed', 'provider' => null, 'model' => null, 'error' => null, 'alt' => $alt,
        'score' => null, 'review' => null, 'checks' => null, 'direction' => $direction, 'composition' => [], 'attempts' => 0];
    try {
        if (!in_array($prov, ['openai', 'gemini'], true)) {
            throw new RuntimeException('No image provider is selected.');
        }
        if (!aiblog_provider_usable($prov)) {
            throw new RuntimeException(aiblog_providers()[$prov] . ' is not enabled or has no API key.');
        }
        $minScore = (float) aiblog_setting('min_image_score');
        $note = '';
        $img = null;
        $review = null;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $r['attempts'] = $attempt;
            $img = aiblog_image($prov, aiblog_image_prompt_directed($article, $direction, $note), $jobId);
            $review = aiblog_image_vision_review($img['bytes'], $article, $direction, $jobId);
            $quick = $review ? ($review['relevance'] + $review['design']) / 2 - ($review['unwanted_text'] ? 1.5 : 0) : 10.0;
            if ($review && $quick < $minScore && $attempt === 1) {
                $note = 'The previous image scored low (' . implode('; ', $review['issues'] ?: ['not relevant or not polished enough']) . '). Make the concept clearer and more specific to the article, with no text in the picture.';
                aiblog_log_call($jobId, $prov, 'image', $img['model'] ?? null, false, 200, 0, null, null, $attempt, 'Image rejected by review, regenerating once: ' . $note);
                continue;
            }
            break;
        }
        $composition = [];
        $paths = aiblog_save_images($img['bytes'], $article['slug'], '', $direction, $category, $composition);
        $bad = aiblog_verify_image_files($paths);
        if ($bad !== null) {
            throw new RuntimeException('Saved image failed verification: ' . $bad);
        }
        $checks = aiblog_image_checks($paths, $article, $direction);
        $r = ['paths' => $paths, 'status' => 'ok', 'provider' => $prov, 'model' => $img['model'], 'error' => null, 'alt' => $alt,
            'score' => aiblog_image_score($checks, $review), 'review' => $review, 'checks' => $checks, 'direction' => $direction, 'composition' => $composition, 'attempts' => $r['attempts']];
        return $r;
    } catch (Throwable $e) {
        $r['error'] = aiblog_redact($e->getMessage());
        $r['provider'] = in_array($prov, ['openai', 'gemini'], true) ? $prov : null;
        aiblog_log_call($jobId, $prov !== '' ? $prov : 'none', 'image', null, false, null, 0, null, null, 1, 'IMAGE GENERATION FAILED — category placeholder used. ' . $r['error']);
    }
    try {
        $paths = aiblog_save_images(aiblog_placeholder_png($category, (string) $article['title']), $article['slug'] . '-placeholder');
        $r['paths'] = $paths;
        $r['alt'] = mb_substr($article['title'] . ' — placeholder illustration', 0, 125);
        $r['score'] = 0.0;
    } catch (Throwable $e) {
        throw new RuntimeException('Image generation failed (' . $r['error'] . ') and the placeholder could not be saved: ' . $e->getMessage());
    }
    return $r;
}

/**
 * Replace ONLY the images of an existing blog (text, URL, SEO untouched).
 * Used to fix an article whose image failed or is unrelated.
 *
 * @return array{0:bool,1:string}
 */
function aiblog_regenerate_image(int $blogId): array
{
    global $m;
    $row = $m->rawQuery('SELECT id, slug, title, excerpt, category, meta_keywords, status FROM ep_blogs WHERE id = ? LIMIT 1', [$blogId]);
    if (!$row) {
        return [false, 'Blog not found.'];
    }
    $b = $row[0];
    $job = $m->rawQuery('SELECT id, art_direction FROM ep_ai_blog_jobs WHERE blog_id = ? ORDER BY id DESC LIMIT 1', [$blogId]);
    $jobId = $job ? (int) $job[0]['id'] : null;
    $kws = array_values(array_filter(array_map('trim', explode(',', (string) $b['meta_keywords']))));
    $article = ['title' => $b['title'], 'slug' => $b['slug'], 'excerpt' => (string) $b['excerpt'], 'focus_keyword' => $kws[0] ?? '', 'secondary_keywords' => array_slice($kws, 1), 'image_prompt' => '', 'image_alt' => $b['title']];
    $direction = null;
    if ($job && !empty($job[0]['art_direction'])) {
        $d = json_decode((string) $job[0]['art_direction'], true);
        if (is_array($d) && !empty($d['concept'])) {
            $direction = aiblog_art_direction_normalise($d, $article, (string) $b['category']);
        }
    }
    $direction = $direction ?? aiblog_art_direction($article, (string) $b['category'], $jobId);
    $res = aiblog_make_image($article, $jobId, (string) $b['category'], $direction);
    if ($res['status'] !== 'ok') {
        // keep the current image; do not swap a possibly-good image for a placeholder
        foreach (['featured', 'card'] as $k) {
            $f = dirname(__DIR__, 2) . '/' . $res['paths'][$k];
            if (is_file($f)) { @unlink($f); @unlink($f . '.webp'); }
        }
        if ($jobId) { aiblog_job_update($jobId, ['image_status' => 'failed', 'image_error' => $res['error']]); }
        return [false, 'Image generation failed — the current image was left unchanged. ' . $res['error']];
    }
    $m->where('id', $blogId);
    $m->update('ep_blogs', ['featured_image' => $res['paths']['featured'], 'blog_thumbnail' => $res['paths']['card'], 'thumb_type' => 'image']);
    if ($jobId) {
        $q = json_decode((string) ($m->rawQuery('SELECT quality_json FROM ep_ai_blog_jobs WHERE id = ?', [$jobId])[0]['quality_json'] ?? ''), true) ?: [];
        $q['image'] = ['score' => $res['score'], 'issues' => $res['checks']['issues'] ?? [], 'review' => $res['review'] ? 'completed' : 'skipped', 'vision' => $res['review'], 'composition' => $res['composition']];
        aiblog_job_update($jobId, ['image_status' => 'ok', 'image_provider' => $res['provider'], 'image_model' => $res['model'], 'image_path' => $res['paths']['featured'], 'image_alt' => $res['alt'], 'image_error' => null,
            'art_direction' => json_encode($direction, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'quality_json' => json_encode($q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }
    return [true, 'New featured image saved: ' . $res['paths']['featured'] . ' (style ' . $direction['style'] . ' — ' . $direction['style_name'] . ', image score ' . $res['score'] . ')'];
}

/* ------------------------------------------------------------------ publish */

/**
 * Insert into the existing ep_blogs table (never updates/deletes other rows).
 * Returns the new blog id.
 */
function aiblog_publish_article(array $a, array $imgs, string $category, bool $publish, ?int $existingBlogId = null): int
{
    global $m;
    $slug = $existingBlogId ? $a['slug'] : aiblog_unique_slug($a['slug']);
    $kw = implode(', ', array_merge([$a['focus_keyword']], $a['secondary_keywords']));
    $data = [
        'slug' => $slug,
        'title' => $a['title'],
        'excerpt' => $a['excerpt'],
        'content' => $a['content_html'],
        'category' => $category,
        'author_name' => 'EduPortal Team',
        'read_time_minutes' => max(1, (int) ceil($a['word_count'] / 200)),
        'featured_image' => $imgs['featured'],
        'blog_thumbnail' => $imgs['card'],
        'thumb_type' => 'image',
        'thumb_icon' => 'sparkles',
        'thumb_gradient_class' => '',
        'meta_title' => $a['seo_title'],
        'meta_description' => $a['meta_description'],
        'meta_keywords' => mb_substr($kw, 0, 500),
        'canonical_url' => 'https://eduportal.pk/blog-post.php?slug=' . urlencode($slug),
        'status' => $publish ? 'published' : 'draft',
        'published_at' => $publish ? date('Y-m-d H:i:s') : null,
    ];
    if ($existingBlogId) {
        $m->where('id', $existingBlogId);
        $m->update('ep_blogs', $data);
        return $existingBlogId;
    }
    $id = $m->insert('ep_blogs', $data);
    if (!$id) {
        throw new RuntimeException('Database insert failed: ' . $m->getLastError());
    }
    return (int) $id;
}


/**
 * Optional second-opinion review by the "Content Review Provider".
 * Returns a rejection reason, or null when approved / review not configured /
 * the reviewer itself failed (an unavailable reviewer must not block publishing;
 * the failure is logged).
 */
function aiblog_review_article(array $article, array $topic, ?int $jobId, string $writtenBy): ?string
{
    $rp = aiblog_setting('review_provider');
    if ($rp === '' || !aiblog_provider_usable($rp)) {
        return null;
    }
    $src = '';
    foreach ($topic['sources'] as $i => $s) {
        $src .= '[' . ($i + 1) . '] ' . $s['title'] . ' — ' . $s['url'] . "\n" . mb_substr((string) $s['excerpt'], 0, 1800) . "\n\n";
    }
    $text = mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($article['content_html']))), 0, 9000);
    $system = 'You are a strict fact-checking editor. Reply with one JSON object only.';
    $user = "SOURCES:\n{$src}\nARTICLE:\n{$text}\n\nCheck whether the article states specific facts, numbers, names or dates that are NOT supported by the SOURCES, or is misleading. "
        . 'Return {"approved": true|false, "issues": ["short description of each unsupported claim"]}. Approve if only general, non-factual commentary goes beyond the sources.';
    try {
        $res = aiblog_text($rp, $system, $user, $jobId, 1200);
        $d = aiblog_parse_json($res['text']);
    } catch (Throwable $e) {
        aiblog_log_call($jobId, $rp, 'review', null, false, null, 0, null, null, 1, 'Review skipped: ' . aiblog_redact($e->getMessage()));
        return null;
    }
    if (($d['approved'] ?? true) === false) {
        $issues = array_slice(array_map('strval', (array) ($d['issues'] ?? [])), 0, 3);
        return $issues ? implode('; ', $issues) : 'reviewer flagged unsupported claims';
    }
    return null;
}

/* ------------------------------------------------------------------ audit */

/** Plain GET without the SSRF guard (used only against our own site). Returns [status, body, contentType]. */
function aiblog_get_own(string $url): array
{
    if (!empty($GLOBALS['EP_AIBLOG_HTTP']) && is_callable($GLOBALS['EP_AIBLOG_HTTP'])) {
        [$st, $b] = ($GLOBALS['EP_AIBLOG_HTTP'])('GET', $url, [], null, 30);
        return [$st, (string) $b, ''];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
    $b = curl_exec($ch);
    $st = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ct = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    return [$st, $b === false ? '' : (string) $b, $ct];
}

/**
 * Quality audit of one blog: SEO metadata, canonical, structured data,
 * content structure, source/internal links (each external link is fetched),
 * image files + public URL, duplicate check.
 *
 * @return array<int,array{group:string,name:string,status:string,detail:string}> status = pass|warn|fail
 */
function aiblog_audit_blog(int $blogId): array
{
    global $m;
    $out = [];
    $add = static function (string $g, string $n, string $st, string $d = '') use (&$out) { $out[] = ['group' => $g, 'name' => $n, 'status' => $st, 'detail' => $d]; };
    $rows = $m->rawQuery('SELECT * FROM ep_blogs WHERE id = ? LIMIT 1', [$blogId]);
    if (!$rows) {
        $add('Record', 'Blog exists', 'fail', 'No blog with id ' . $blogId);
        return $out;
    }
    $b = $rows[0];
    $job = ($m->rawQuery('SELECT * FROM ep_ai_blog_jobs WHERE blog_id = ? ORDER BY id DESC LIMIT 1', [$blogId]))[0] ?? null;
    $base = aiblog_site_base();
    $slug = (string) $b['slug'];

    // --- SEO metadata
    $mt = mb_strlen((string) $b['meta_title']);
    $md = mb_strlen((string) $b['meta_description']);
    $add('SEO', 'Meta title length', $mt >= 10 && $mt <= 60 ? 'pass' : ($mt > 0 ? 'warn' : 'fail'), $mt . ' chars (target 10–60)');
    $add('SEO', 'Meta description length', $md >= 70 && $md <= 160 ? 'pass' : ($md > 0 ? 'warn' : 'fail'), $md . ' chars (target 70–160)');
    $add('SEO', 'Meta keywords', trim((string) $b['meta_keywords']) !== '' ? 'pass' : 'warn', (string) $b['meta_keywords']);
    $add('SEO', 'Slug format', preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) ? 'pass' : 'fail', $slug);
    $dupSlug = (int) $m->rawQuery('SELECT COUNT(*) c FROM ep_blogs WHERE slug = ?', [$slug])[0]['c'];
    $add('SEO', 'Slug unique', $dupSlug === 1 ? 'pass' : 'fail', (string) $dupSlug . ' row(s)');

    // --- canonical + rendered page
    $expectCanon = 'https://eduportal.pk/blog-post.php?slug=' . urlencode($slug);
    $canon = trim((string) $b['canonical_url']);
    $add('Canonical', 'Stored canonical URL', $canon === $expectCanon ? 'pass' : ($canon === '' ? 'warn' : 'fail'), $canon === '' ? 'empty (page falls back to the same URL)' : $canon);
    [$st, $html] = aiblog_get_own($base . '/blog-post.php?slug=' . rawurlencode($slug));
    if ($b['status'] !== 'published') {
        $add('Canonical', 'Public page', 'warn', 'Not published — public page checks skipped');
    } elseif ($st !== 200) {
        $add('Canonical', 'Public page', 'fail', 'HTTP ' . $st);
    } else {
        $add('Canonical', 'Public page', 'pass', 'HTTP 200');
        preg_match_all('#<link[^>]+rel="canonical"[^>]*href="([^"]+)"#i', $html, $cm);
        $cn = count($cm[1]);
        $add('Canonical', 'Exactly one canonical tag', $cn === 1 ? 'pass' : 'fail', $cn . ' found');
        $add('Canonical', 'Canonical equals article URL', $cn === 1 && html_entity_decode($cm[1][0]) === $expectCanon ? 'pass' : 'fail', $cn ? html_entity_decode($cm[1][0]) : '—');
        foreach (['og:title', 'og:description', 'og:image', 'og:type'] as $og) {
            $add('SEO', 'Open Graph ' . $og, preg_match('#property="' . preg_quote($og, '#') . '"\s+content="[^"]+"#i', $html) ? 'pass' : 'fail');
        }
        $ldOk = false;
        if (preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $lm)) {
            foreach ($lm[1] as $j) {
                $d = json_decode($j, true);
                if (is_array($d) && ($d['@type'] ?? '') === 'BlogPosting' && !empty($d['headline']) && !empty($d['image']) && !empty($d['datePublished'])) { $ldOk = true; }
            }
        }
        $add('SEO', 'Article structured data (BlogPosting)', $ldOk ? 'pass' : 'fail');
        $add('SEO', 'Page contains the title', stripos($html, htmlspecialchars((string) $b['title'], ENT_QUOTES)) !== false || stripos($html, (string) $b['title']) !== false ? 'pass' : 'fail');
        [$sts, $sm] = aiblog_get_own($base . '/sitemap.xml');
        $add('SEO', 'Listed in sitemap.xml', $sts === 200 && stripos($sm, 'slug=' . rawurlencode($slug)) !== false ? 'pass' : 'fail');
    }

    // --- content structure
    $content = (string) $b['content'];
    $words = aiblog_word_count($content);
    $add('Content', 'Word count', $words >= 1000 && $words <= 2200 ? 'pass' : 'warn', (string) $words);
    $add('Content', 'H2 sections (>=4)', substr_count(strtolower($content), '<h2') >= 4 ? 'pass' : 'warn', (string) substr_count(strtolower($content), '<h2'));
    $add('Content', 'FAQ section', preg_match('#<h2[^>]*>\s*(frequently asked questions|faqs?)#i', $content) ? 'pass' : 'warn');
    $add('Content', 'Conclusion section', preg_match('#<h2[^>]*>\s*conclusion#i', $content) ? 'pass' : 'warn');
    $add('Content', 'No scripts / inline handlers', !preg_match('#<script|\son\w+\s*=#i', $content) ? 'pass' : 'fail');

    // --- links
    $allowed = [];
    if ($job && !empty($job['sources_json'])) {
        foreach ((array) json_decode((string) $job['sources_json'], true) as $s) { $allowed[] = rtrim((string) ($s['url'] ?? ''), '/'); }
    }
    $internal = aiblog_internal_pages();
    preg_match_all('#<a\s[^>]*href="([^"]*)"#i', $content, $lm2);
    $ext = []; $int = 0; $badInt = [];
    foreach (array_unique($lm2[1]) as $href) {
        $href = html_entity_decode($href);
        if (preg_match('#^https?://#i', $href)) { $ext[] = $href; continue; }
        $path = trim((string) parse_url($href, PHP_URL_PATH), '/');
        if (isset($internal[$path])) { $int++; } else { $badInt[] = $href; }
    }
    $add('Links', 'Internal links valid (>=2)', $int >= 2 && !$badInt ? 'pass' : 'fail', $int . ' valid' . ($badInt ? '; broken: ' . implode(', ', $badInt) : ''));
    $add('Links', 'Cites at least one external source', $ext ? 'pass' : 'fail', (string) count($ext));
    foreach ($ext as $u) {
        if ($allowed && !in_array(rtrim($u, '/'), $allowed, true)) {
            $add('Links', 'Source is a verified research URL', 'fail', $u . ' was not one of the researched sources');
            continue;
        }
        [$sx, , ] = aiblog_fetch($u, 25);
        $add('Links', 'Source link reachable', $sx === 200 ? 'pass' : 'fail', 'HTTP ' . $sx . ' ' . $u);
    }

    // --- images
    $paths = ['featured' => (string) $b['featured_image'], 'card' => (string) $b['blog_thumbnail']];
    $isGenericBanner = in_array(basename($paths['featured']), ['og-share.jpg', 'dashboard.png', 'logo.jpg'], true);
    $add('Image', 'Not the generic EduPortal banner', $isGenericBanner ? 'fail' : 'pass', $paths['featured']);
    $bad = aiblog_verify_image_files($paths);
    $add('Image', 'Files exist, JPEG, 1200x630 / 600x400', $bad === null ? 'pass' : 'fail', $bad ?? $paths['featured']);
    if ($b['status'] === 'published' && $paths['featured'] !== '') {
        [$si, $ib, $ct] = aiblog_get_own($base . '/' . ltrim($paths['featured'], '/'));
        $add('Image', 'Public image URL', $si === 200 && strlen($ib) > 4000 ? 'pass' : 'fail', 'HTTP ' . $si . ($ct !== '' ? ' ' . $ct : ''));
    }
    if ($job) {
        $add('Image', 'Generation status recorded', $job['image_status'] === 'ok' ? 'pass' : 'fail', (string) $job['image_status'] . ($job['image_error'] ? ' — ' . $job['image_error'] : ''));
        $add('Image', 'Alt text', trim((string) $job['image_alt']) !== '' ? 'pass' : 'warn', (string) $job['image_alt']);
    }

    // --- duplicates
    $dups = [];
    foreach ($m->rawQuery('SELECT id, title FROM ep_blogs WHERE id <> ?', [$blogId]) as $o) {
        if (aiblog_similarity((string) $b['title'], (string) $o['title']) >= 0.8) { $dups[] = '#' . $o['id'] . ' ' . $o['title']; }
    }
    $add('Duplicates', 'No near-duplicate title', $dups ? 'fail' : 'pass', implode('; ', $dups));
    if ($job && $job['source_url']) {
        $same = (int) $m->rawQuery('SELECT COUNT(DISTINCT blog_id) c FROM ep_ai_blog_jobs WHERE source_url = ? AND blog_id IS NOT NULL', [$job['source_url']])[0]['c'];
        $add('Duplicates', 'Source used by only one article', $same <= 1 ? 'pass' : 'fail', $same . ' article(s) from ' . $job['source_url']);
    }
    return $out;
}

/**
 * Real image-generation test: one live request to the configured image
 * provider, saved under a test slug and verified. Nothing is published.
 *
 * @return array{0:bool,1:string,2?:string}
 */
function aiblog_test_image(): array
{
    $prov = aiblog_setting('image_provider');
    if (!in_array($prov, ['openai', 'gemini'], true) || !aiblog_provider_usable($prov)) {
        return [false, 'No enabled image provider with a saved key is selected.'];
    }
    $t0 = microtime(true);
    try {
        $article = ['title' => 'AI safety checklist for school leaders', 'focus_keyword' => 'AI safety in schools', 'secondary_keywords' => ['student data privacy'], 'image_prompt' => 'a protective shield over a laptop and tablet used by students, with data-privacy padlock icons', 'slug' => 'ai-image-test'];
        $img = aiblog_image($prov, aiblog_image_prompt($article), null);
        foreach (glob(dirname(__DIR__, 2) . '/assets/blog-thumbnail/ai-image-test*') ?: [] as $old) { @unlink($old); }
        $paths = aiblog_save_images($img['bytes'], 'ai-image-test');
        $bad = aiblog_verify_image_files($paths);
        if ($bad !== null) {
            return [false, 'Image was generated but failed verification: ' . $bad];
        }
        $info = getimagesize(dirname(__DIR__, 2) . '/' . $paths['featured']);
        return [true, sprintf('%s/%s generated a %d-byte source image in %.1fs; saved %s (%dx%d JPEG).', $prov, $img['model'], strlen($img['bytes']), microtime(true) - $t0, $paths['featured'], $info[0], $info[1]), $paths['featured']];
    } catch (Throwable $e) {
        return [false, aiblog_kind_label($e instanceof AiBlogApiError ? $e->kind : 'other') . ' — ' . aiblog_redact($e->getMessage())];
    }
}
