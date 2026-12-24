<?php
/**
 * AI Blog Automation — art direction, branded composition and image review.
 *
 * The image model only produces the artwork (no text). Headline, category chip
 * and the real EduPortal logo are composed afterwards with GD, so typography is
 * always spelled correctly and the logo is never redrawn or distorted.
 */

/** @return array<string,array{name:string,brief:string,overlay:string}> */
function aiblog_art_styles(): array
{
    return [
        'A' => ['name' => 'Premium Editorial Cover', 'overlay' => 'headline',
            'brief' => 'A premium magazine-cover look: one bold, simple focal metaphor, strong visual hierarchy, confident scale contrast, refined restrained colour, calm negative space across the lower third. Polished, sophisticated, uncluttered.'],
        'B' => ['name' => 'Corporate Editorial Photography', 'overlay' => 'chip',
            'brief' => 'Realistic documentary-style editorial photograph: natural light, shallow depth of field, authentic school / office / device context, believable materials and textures. People, if any, are seen from behind, in silhouette or out of focus — never identifiable. Looks like a commissioned photo for a business magazine, not stock-photo clichés.'],
        'C' => ['name' => 'Professional Technology Illustration', 'overlay' => 'chip',
            'brief' => 'Refined modern vector illustration with subtle depth: clean geometric shapes, a precise isometric or flat layered scene that explains the idea, harmonious restrained palette, no clutter, consistent line weight.'],
        'D' => ['name' => 'Premium Infographic', 'overlay' => 'chip',
            'brief' => 'A premium infographic-style diagram that explains the concept visually: clear flow, nodes, bars or stages built from simple shapes and icons, generous spacing, strong alignment, clean grid. Absolutely no words or numbers inside the artwork — meaning is carried by shape and layout.'],
        'E' => ['name' => 'Conceptual Technology Artwork', 'overlay' => 'headline',
            'brief' => 'Conceptual, thoughtful artwork: a single striking idea expressed abstractly or metaphorically, matte textures, intentional lighting, mood over detail, sophisticated colour. Original and memorable, not the usual glowing-circuit or robot imagery.'],
    ];
}

/** Styles used by the most recent jobs (newest first). */
function aiblog_recent_styles(int $n = 3): array
{
    global $m;
    $out = [];
    try {
        foreach ($m->rawQuery('SELECT art_direction FROM ep_ai_blog_jobs WHERE art_direction IS NOT NULL ORDER BY id DESC LIMIT ' . (int) $n) as $r) {
            $d = json_decode((string) $r['art_direction'], true);
            if (is_array($d) && !empty($d['style'])) {
                $out[] = (string) $d['style'];
            }
        }
    } catch (Throwable $e) {
    }
    return $out;
}

/** Rank styles for a topic (best first) from the article text; deterministic. */
function aiblog_style_ranking(array $article, string $category): array
{
    $t = mb_strtolower($article['title'] . ' ' . ($article['focus_keyword'] ?? '') . ' ' . $category . ' ' . ($article['excerpt'] ?? ''));
    $score = ['A' => 1.0, 'B' => 0.0, 'C' => 0.0, 'D' => 0.0, 'E' => 0.0];
    $rules = [
        'D' => '/\b(compar\w*|versus|vs\.?|cost|pricing|statistic\w*|data|report|survey|benchmark|checklist|steps?|framework|roadmap|process|workflow|guide)\b/',
        'C' => '/\b(security|cyber\w*|breach|privacy|cloud|devops|api|software|code|developer\w*|automation|integration|saas|platform|infrastructure|backup)\b/',
        'B' => '/\b(teachers?|classrooms?|students?|parents?|principals?|schools?|learning|educat\w*|campus|staff|attendance)\b/',
        'E' => '/\b(ai|artificial|machine learning|llm|agents?|generative|future|ethic\w*|intelligence|models?|chatbot\w*)\b/',
    ];
    foreach ($rules as $k => $re) {
        $score[$k] += preg_match_all($re, $t);
    }
    arsort($score);
    return array_keys($score);
}

function aiblog_headline_from_title(string $title): string
{
    $t = trim(preg_replace('/\s+/', ' ', strip_tags($title)));
    $t = preg_replace('/\s*[:|—–-]\s*(?:what|how|why)\b.*$/iu', '', $t) ?: $t;     // trim subtitle clauses when the lead is already a headline
    $w = preg_split('/\s+/u', $t);
    if (count($w) > 9) {
        $t = rtrim(implode(' ', array_slice($w, 0, 9)), ',:;-');
    }
    return rtrim($t, '.');
}

/**
 * Deterministic art direction (also the fallback when the model call fails).
 *
 * @return array<string,mixed>
 */
function aiblog_art_direction_fallback(array $article, string $category, ?array $recent = null): array
{
    $recent = $recent ?? aiblog_recent_styles();
    $rank = aiblog_style_ranking($article, $category);
    $style = $rank[0];
    foreach ($rank as $cand) {                         // never repeat the previous style; prefer one not in the last 2
        if (!in_array($cand, array_slice($recent, 0, 2), true)) { $style = $cand; break; }
    }
    if ($style === ($recent[0] ?? null)) {
        foreach ($rank as $cand) {
            if ($cand !== $recent[0]) { $style = $cand; break; }
        }
    }
    $kw = trim((string) ($article['focus_keyword'] ?? '')) ?: $article['title'];
    $concept = trim((string) ($article['image_prompt'] ?? ''));
    if (mb_strlen($concept) < 25 || !array_intersect(aiblog_tokens($concept), aiblog_tokens($article['title'] . ' ' . $kw))) {
        $concept = 'One clear visual metaphor for "' . $kw . '" as it applies to a school: show the concrete objects and situation involved rather than abstract shapes';
    }
    return aiblog_art_direction_normalise([
        'style' => $style,
        'concept' => $concept,
        'audience' => 'School owners, principals, administrators and teachers in Pakistan',
        'storytelling' => 'The image should let a reader guess the article topic at a glance: ' . $kw . '.',
        'composition' => 'Landscape 3:2, one dominant focal point, clear hierarchy, calm negative space in the lower third and the top corners for later typography.',
        'lighting' => $style === 'B' ? 'Soft natural window light, gentle contrast' : 'Soft directional light, controlled contrast, subtle depth',
        'palette' => 'Deep navy (#0f1419, #1a2332), clean white, one warm orange (#f28c28) accent, small amounts of a complementary muted tone',
        'typography' => ['headline' => aiblog_headline_from_title((string) $article['title'])],
        'branding' => 'EduPortal orange accent; logo, headline and category label are added afterwards by the publisher',
        'purpose' => 'Featured cover and listing card for the EduPortal blog',
        'source' => 'deterministic',
    ], $article, $category);
}

/** Validate/complete an art-direction array (always returns a usable one). */
function aiblog_art_direction_normalise(array $d, array $article, string $category): array
{
    $styles = aiblog_art_styles();
    $style = strtoupper(trim((string) ($d['style'] ?? '')));
    if (!isset($styles[$style])) {
        $style = 'A';
    }
    $s = static fn($k, $max = 400) => mb_substr(trim(strip_tags((string) ($d[$k] ?? ''))), 0, $max);
    $headline = trim(strip_tags((string) ($d['typography']['headline'] ?? ($d['headline'] ?? ''))));
    if ($headline === '' || count(preg_split('/\s+/u', $headline)) > 10) {
        $headline = aiblog_headline_from_title((string) $article['title']);
    }
    return [
        'style' => $style,
        'style_name' => $styles[$style]['name'],
        'concept' => $s('concept', 500),
        'audience' => $s('audience', 200),
        'storytelling' => $s('storytelling'),
        'composition' => $s('composition'),
        'lighting' => $s('lighting', 200),
        'palette' => $s('palette', 250),
        'typography' => ['headline' => mb_substr($headline, 0, 90), 'font' => 'Inter ExtraBold', 'rendered_by' => 'publisher (GD), not by the image model'],
        'branding' => $s('branding', 250),
        'purpose' => $s('purpose', 250),
        'category' => $category,
        'source' => in_array($d['source'] ?? '', ['model', 'deterministic'], true) ? $d['source'] : 'model',
    ];
}

/**
 * Art-direction step: one concept per article, chosen to differ from recent covers.
 * Uses the text model when enabled; otherwise (or on failure) the deterministic fallback.
 */
function aiblog_art_direction(array $article, string $category, ?int $jobId = null): array
{
    $recent = aiblog_recent_styles();
    $fallback = aiblog_art_direction_fallback($article, $category, $recent);
    if (aiblog_setting('art_direction') !== '1' || !aiblog_provider_usable(aiblog_setting('primary_provider'))) {
        return $fallback;
    }
    $styles = '';
    foreach (aiblog_art_styles() as $k => $v) {
        $styles .= "$k = {$v['name']}: {$v['brief']}\n";
    }
    $system = 'You are an art director at a premium technology magazine. You write precise, original image briefs. Reply with one JSON object only.';
    $user = "ARTICLE TITLE: {$article['title']}\nCATEGORY: {$category}\nSUMMARY: " . ($article['excerpt'] ?? '') . "\nKEYWORD: " . ($article['focus_keyword'] ?? '') . "\nWRITER'S IDEA: " . ($article['image_prompt'] ?? '')
        . "\nRECENTLY USED STYLES (newest first): " . ($recent ? implode(', ', $recent) : 'none') . "\n\nAVAILABLE STYLES:\n{$styles}\n"
        . "Choose the ONE style that best fits this topic and differs from the most recent cover unless the topic clearly demands it. Create a unique, specific visual concept for THIS article (not a generic technology image; avoid robots, glowing brains, neon circuits, floating holograms, generic dashboards). The image itself must contain no text; the publisher adds the headline, category chip and EduPortal logo.\n"
        . 'Return {"style":"A-E","concept":"2-3 sentences describing the exact scene/metaphor","audience":"","storytelling":"what the image communicates","composition":"framing, focal point, where negative space is","lighting":"","palette":"colours (EduPortal navy/white/orange #f28c28 as base)","typography":{"headline":"max 8 words, a sharp headline for the cover (not necessarily the full title)"},"branding":"how brand accents are used","purpose":"where/why the image is used"}';
    try {
        $res = aiblog_text(aiblog_setting('primary_provider'), $system, $user, $jobId, 1100);
        $d = aiblog_parse_json($res['text']);
        if (mb_strlen(trim((string) ($d['concept'] ?? ''))) < 25) {
            throw new RuntimeException('concept missing');
        }
        $d['source'] = 'model';
        $ad = aiblog_art_direction_normalise($d, $article, $category);
        // enforce variety: do not repeat the previous cover style twice in a row
        if ($recent && $ad['style'] === $recent[0] && $fallback['style'] !== $recent[0]) {
            $ad['style'] = $fallback['style'];
            $ad['style_name'] = aiblog_art_styles()[$fallback['style']]['name'];
            $ad['note'] = 'style switched to avoid repeating the previous cover';
        }
        // concept must be about this article
        if (!array_intersect(aiblog_tokens($ad['concept'] . ' ' . $ad['storytelling']), aiblog_tokens($article['title'] . ' ' . ($article['focus_keyword'] ?? '') . ' ' . ($article['excerpt'] ?? '')))) {
            $ad['concept'] = $fallback['concept'];
            $ad['note'] = trim(($ad['note'] ?? '') . ' concept replaced: not related to the article');
        }
        return $ad;
    } catch (Throwable $e) {
        aiblog_log_call($jobId, aiblog_setting('primary_provider'), 'art_direction', null, false, null, 0, null, null, 1, 'Art direction fell back to deterministic: ' . aiblog_redact($e->getMessage()));
        return $fallback;
    }
}

/** Image-model prompt built from the art direction (no text inside the artwork). */
function aiblog_image_prompt_directed(array $article, array $ad, string $retryNote = ''): string
{
    $styles = aiblog_art_styles();
    $st = $styles[$ad['style']] ?? $styles['A'];
    $p = 'Create a high-quality landscape (3:2) image for a professional blog article titled "' . $article['title'] . '".' . "\n"
        . 'VISUAL STYLE — ' . $st['name'] . ': ' . $st['brief'] . "\n"
        . 'CONCEPT: ' . $ad['concept'] . "\n"
        . ($ad['storytelling'] !== '' ? 'WHAT IT SHOULD COMMUNICATE: ' . $ad['storytelling'] . "\n" : '')
        . ($ad['composition'] !== '' ? 'COMPOSITION: ' . $ad['composition'] . "\n" : '')
        . ($ad['lighting'] !== '' ? 'LIGHTING: ' . $ad['lighting'] . "\n" : '')
        . 'PALETTE: ' . ($ad['palette'] !== '' ? $ad['palette'] : 'deep navy, white and a warm orange (#f28c28) accent') . "\n"
        . 'STRICT RULES: no text, letters, numbers, captions, logos, watermarks or UI screenshots anywhere in the image (the publisher adds typography and the logo afterwards). '
        . 'No recognisable real people. Keep calm negative space for overlaid text. Avoid stereotypical AI imagery (glowing brains, humanoid robots, neon circuit boards, floating holograms), excessive gradients or glow, random 3D icons, and generic school-management dashboards or stock classroom shots. Subtle, refined, professional.';
    return $retryNote !== '' ? $p . "\nIMPORTANT CORRECTION FROM THE PREVIOUS ATTEMPT: " . $retryNote : $p;
}

/* ------------------------------------------------------------------ composition */

function aiblog_brand_paths(): array
{
    $root = dirname(__DIR__, 2) . '/assets/';
    return ['bold' => $root . 'fonts/Inter-800.ttf', 'semi' => $root . 'fonts/Inter-700.ttf', 'logo' => $root . 'logo.jpg'];
}

function aiblog_can_typeset(): bool
{
    $p = aiblog_brand_paths();
    return function_exists('imagettftext') && is_file($p['bold']) && is_file($p['semi']);
}

function aiblog_rrect($im, int $x1, int $y1, int $x2, int $y2, int $r, int $color): void
{
    $r = max(1, min($r, (int) (($x2 - $x1) / 2), (int) (($y2 - $y1) / 2)));
    imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $color);
    imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $color);
    foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) {
        imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $color);
    }
}

/** Width/height in px of $text at $px pixel size. */
function aiblog_text_box(string $font, int $px, string $text): array
{
    $b = imagettfbbox($px * 0.75, 0, $font, $text);
    return [(int) abs($b[2] - $b[0]), (int) abs($b[7] - $b[1])];
}

/** @return string[] lines */
function aiblog_wrap_text(string $font, int $px, string $text, int $maxW): array
{
    $lines = [];
    $cur = '';
    foreach (preg_split('/\s+/u', trim($text)) as $word) {
        $try = $cur === '' ? $word : $cur . ' ' . $word;
        if ($cur !== '' && aiblog_text_box($font, $px, $try)[0] > $maxW) {
            $lines[] = $cur;
            $cur = $word;
        } else {
            $cur = $try;
        }
    }
    if ($cur !== '') {
        $lines[] = $cur;
    }
    return $lines;
}

/**
 * Compose brand elements onto an already-cropped canvas.
 * Returns what was applied so tests/dashboard can report it honestly.
 *
 * @return array{headline:bool,chip:bool,logo:bool,lines:int}
 */
function aiblog_compose_brand($im, int $w, int $h, array $ad, string $category, bool $withHeadline): array
{
    $done = ['headline' => false, 'chip' => false, 'logo' => false, 'lines' => 0];
    $paths = aiblog_brand_paths();
    $typeset = aiblog_can_typeset();
    $pad = (int) round($w * 0.04);
    imagealphablending($im, true);
    $navy = [15, 20, 25];

    // headline band (styles A / E, featured size only)
    $style = $ad['style'] ?? 'A';
    $headline = (string) ($ad['typography']['headline'] ?? '');
    if ($withHeadline && $typeset && $headline !== '' && in_array($style, ['A', 'E'], true)) {
        $maxW = (int) ($w - 2 * $pad - $w * 0.08);
        $px = (int) round($w * 0.052);
        do {
            $lines = aiblog_wrap_text($paths['bold'], $px, $headline, $maxW);
            if (count($lines) <= 3) { break; }
            $px -= 3;
        } while ($px > 22);
        $lineH = (int) round($px * 1.22);
        $bandH = (int) ($pad * 1.6 + count($lines) * $lineH + 14);
        $y0 = $h - $bandH;
        $fade = (int) ($h * 0.16);                                            // soft ramp up into the artwork
        for ($y = $y0 - $fade; $y < $h; $y++) {
            $op = $y < $y0 ? 0.62 * (($y - ($y0 - $fade)) / $fade) ** 1.3 : 0.62 + 0.30 * (($y - $y0) / max(1, $bandH));
            imagefilledrectangle($im, 0, $y, $w, $y, imagecolorallocatealpha($im, $navy[0], $navy[1], $navy[2], max(0, min(127, (int) round(127 * (1 - $op))))));
        }
        $orange = imagecolorallocate($im, 242, 140, 40);
        imagefilledrectangle($im, $pad, $y0 + (int) ($pad * 0.5), $pad + (int) ($w * 0.06), $y0 + (int) ($pad * 0.5) + 5, $orange);
        $white = imagecolorallocate($im, 255, 255, 255);
        $ty = $y0 + (int) ($pad * 0.5) + 14 + $px;
        foreach ($lines as $ln) {
            imagettftext($im, $px * 0.75, 0, $pad, $ty, $white, $paths['bold'], $ln);
            $ty += $lineH;
        }
        $done['headline'] = true;
        $done['lines'] = count($lines);
    }

    // category chip (top-left)
    $label = mb_strtoupper(mb_substr(trim($category), 0, 30));
    $chipH = (int) round($h * ($w > 900 ? 0.075 : 0.085));
    $logoH = (int) round($chipH * 1.18);
    if ($typeset && $label !== '') {
        $px = (int) round($chipH * 0.42);
        [$tw] = aiblog_text_box($paths['semi'], $px, $label);
        $cw = $tw + (int) ($chipH * 0.9);
        aiblog_rrect($im, $pad, $pad, $pad + $cw, $pad + $chipH, (int) ($chipH / 2), imagecolorallocate($im, 242, 140, 40));
        imagettftext($im, $px * 0.75, 0, $pad + (int) ($chipH * 0.45), $pad + (int) ($chipH * 0.5 + $px * 0.36), imagecolorallocate($im, 15, 20, 25), $paths['semi'], $label);
        $done['chip'] = true;
    }

    // real logo on a white pill (top-right) — proportional scale only
    if (is_file($paths['logo']) && ($lg = @imagecreatefromjpeg($paths['logo']))) {
        $lw = imagesx($lg);
        $lh = imagesy($lg);
        $padIn = (int) round($logoH * 0.22);
        $th = $logoH - 2 * $padIn;
        $tw = (int) round($lw * $th / $lh);
        $pw = $tw + 2 * $padIn + (int) ($padIn * 0.6);
        $x1 = $w - $pad - $pw;
        aiblog_rrect($im, $x1, $pad, $w - $pad, $pad + $logoH, (int) ($logoH / 2.4), imagecolorallocate($im, 255, 255, 255));
        imagecopyresampled($im, $lg, $x1 + (int) (($pw - $tw) / 2), $pad + $padIn, 0, 0, $tw, $th, $lw, $lh);
        imagedestroy($lg);
        $done['logo'] = true;
    }
    return $done;
}

/* ------------------------------------------------------------------ checks */

/**
 * Deterministic image checks on the saved files.
 *
 * @return array{score:float,issues:string[]}
 */
function aiblog_image_checks(array $paths, array $article, array $ad): array
{
    $issues = [];
    $bad = aiblog_verify_image_files($paths);
    if ($bad !== null) {
        return ['score' => 0.0, 'issues' => [$bad]];
    }
    $score = 9.0;
    $root = dirname(__DIR__, 2) . '/';
    $im = @imagecreatefromjpeg($root . $paths['featured']);
    if ($im) {
        $vals = [];
        for ($i = 0; $i < 24; $i++) {
            for ($j = 0; $j < 14; $j++) {
                $c = imagecolorat($im, (int) (($i + 0.5) * 1200 / 24), (int) (($j + 0.5) * 630 / 14));
                $vals[] = (0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255));
            }
        }
        imagedestroy($im);
        $mean = array_sum($vals) / count($vals);
        $sd = sqrt(array_sum(array_map(static fn($v) => ($v - $mean) ** 2, $vals)) / count($vals));
        if ($sd < 12) {
            $issues[] = 'Image is almost a flat colour (no real artwork).';
            $score -= 5;
        }
    }
    if (filesize($root . $paths['featured']) < 25000) {
        $issues[] = 'Featured image file is very small, likely low detail.';
        $score -= 1.5;
    }
    $ref = aiblog_tokens($article['title'] . ' ' . ($article['focus_keyword'] ?? '') . ' ' . implode(' ', (array) ($article['secondary_keywords'] ?? [])));
    if (count(array_intersect(aiblog_tokens((string) ($article['image_alt'] ?? '')), $ref)) < 1) {
        $issues[] = 'Alt text does not describe the article topic.';
        $score -= 2;
    }
    if (count(array_intersect(aiblog_tokens((string) ($ad['concept'] ?? '') . ' ' . ($ad['storytelling'] ?? '')), $ref)) < 1) {
        $issues[] = 'Visual concept is not related to the article topic.';
        $score -= 3;
    }
    return ['score' => round(max(0.0, $score), 1), 'issues' => $issues];
}

/**
 * Optional vision review of the generated artwork (OpenAI vision-capable text model).
 * Returns null when unavailable — reported as "skipped", never as a pass.
 *
 * @return array{relevance:float,design:float,issues:string[],unwanted_text:bool,cliche:bool}|null
 */
function aiblog_image_vision_review(string $bytes, array $article, array $ad, ?int $jobId): ?array
{
    if (aiblog_setting('image_review') !== '1' || !aiblog_provider_usable('openai') || !function_exists('imagecreatefromstring')) {
        return null;
    }
    try {
        $src = @imagecreatefromstring($bytes);
        if (!$src) {
            return null;
        }
        $w = min(768, imagesx($src));
        $small = imagescale($src, $w);
        imagedestroy($src);
        ob_start();
        imagejpeg($small, null, 78);
        $jpg = (string) ob_get_clean();
        imagedestroy($small);
        $model = aiblog_setting('model_openai');
        $prompt = 'You are an art editor at a premium technology publication. Judge this cover artwork for the article "' . $article['title'] . '" (category: ' . ($ad['category'] ?? '') . ', intended style: ' . ($ad['style_name'] ?? '')
            . ', concept: ' . ($ad['concept'] ?? '') . '). The publisher adds the headline, category chip and logo afterwards, so the artwork itself should contain NO text. '
            . 'Score 1-10 (be strict): relevance (clearly about this topic), design (professional composition, colour, polish; not clip-art or stereotypical AI imagery). '
            . 'Return JSON: {"relevance":0,"design":0,"unwanted_text":true|false,"cliche":true|false,"issues":["short"]}';
        $r = aiblog_http_json('openai', 'image_review', $model, 'POST', 'https://api.openai.com/v1/chat/completions',
            ['Authorization: Bearer ' . aiblog_key('openai')],
            ['model' => $model, 'response_format' => ['type' => 'json_object'], 'max_completion_tokens' => 500,
             'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => $prompt], ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . base64_encode($jpg), 'detail' => 'low']]]]]], $jobId, 1);
        $d = aiblog_parse_json((string) ($r['data']['choices'][0]['message']['content'] ?? ''));
        if (!is_numeric($d['relevance'] ?? null) || !is_numeric($d['design'] ?? null)) {
            throw new RuntimeException('malformed image review');
        }
        return [
            'relevance' => (float) max(1, min(10, (float) $d['relevance'])),
            'design' => (float) max(1, min(10, (float) $d['design'])),
            'issues' => array_slice(array_map(static fn($x) => mb_substr((string) $x, 0, 200), (array) ($d['issues'] ?? [])), 0, 5),
            'unwanted_text' => !empty($d['unwanted_text']),
            'cliche' => !empty($d['cliche']),
        ];
    } catch (Throwable $e) {
        aiblog_log_call($jobId, 'openai', 'image_review', null, false, null, 0, null, null, 1, 'Image review skipped: ' . aiblog_redact($e->getMessage()));
        return null;
    }
}

/** Combine deterministic checks and (optional) vision review into one 0-10 image score. */
function aiblog_image_score(array $checks, ?array $review): float
{
    $s = $checks['score'];
    if ($review) {
        $v = ($review['relevance'] + $review['design']) / 2;
        if ($review['unwanted_text']) { $v -= 1.5; }
        if ($review['cliche']) { $v -= 0.8; }
        $s = min($s, max(0.0, $v));
    }
    return round($s, 1);
}
