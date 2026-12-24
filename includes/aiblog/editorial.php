<?php
/**
 * AI Blog Automation — premium editorial layer.
 *
 *  - editorial prompts (voice, structure judgement)
 *  - deterministic style lint (repetition, generic intros, cliché density)
 *  - structure + source verification
 *  - AI editorial review -> revision loop -> quality score -> publish / draft decision
 *  - optional source-backed inline visual (chart / process)
 *
 * Nothing here claims an "AI detector score": the checks measure writing
 * quality signals (repetition, specificity, sourcing) and are labelled as such.
 */

/* ------------------------------------------------------------------ prompts */

function aiblog_editorial_system_prompt(): string
{
    return <<<'TXT'
You are a senior editor-in-chief writing for EduPortal (eduportal.pk), school management software (ERP) used by schools in Pakistan. Readers: school owners, principals, administrators, teachers and education professionals.

VOICE
- Write like an experienced human editor who has seen schools run: specific, calm, confident, occasionally dry. Vary sentence length and openings; mix short punchy sentences with longer explanatory ones. Use concrete nouns and verbs over abstractions.
- Give the reader something they can use: a decision framework, a trade-off, a risk to watch, a question to ask a vendor, a small first step. Original analysis beats paraphrase; never just rewrite the source.
- No exaggeration, no marketing hype, no keyword stuffing. Do not claim EduPortal does something unless it is clearly part of the INTERNAL PAGES list.
- Avoid stock phrases and empty openers ("in today's fast-paced world", "in the ever-evolving landscape", "now more than ever", "unlock the power of", "game-changer", "seamless", "cutting-edge", "delve", "it is important to note"). Do not replace them with equally generic substitutes: start with the actual situation, a concrete scenario, a tension or a fact from the source.
- Do not start many sentences or paragraphs the same way. Do not repeat the same idea in different words to fill space.

FACTS AND SOURCES
- Every factual claim (statistics, dates, names, product features, quotes) must come from the SOURCE MATERIAL. Never invent a number, a quote, a study, a date or a URL. If the source does not give a figure, do not give one; reason qualitatively instead.
- Quote sources only verbatim and sparingly; otherwise paraphrase and attribute ("according to ...").
- External links: ONLY the exact URLs listed under SOURCES. Internal links: ONLY the listed INTERNAL PAGES as relative links such as <a href="/features/fee-management">…</a>, 2 to 5 of them, placed where genuinely helpful.
- Practical examples must be framed as illustrative scenarios ("Imagine a 600-student school…"), never as real events.

STRUCTURE (use editorial judgement, not a template)
- Choose the shape that fits the topic: analysis, explainer, how-to, comparison, checklist, opinion-led briefing. Headings (<h2>, optional <h3>) must be meaningful and specific, never "Introduction" or "Overview".
- Use bullet lists only where the content is truly a list. Use a <table> only for a real comparison. Add an FAQ section only if readers would genuinely ask follow-up questions. Finish with a meaningful closing section (any fitting title) that gives the reader a next step, then a "Sources" section.
- Return ONLY one JSON object, no markdown fences, no commentary.
TXT;
}

function aiblog_editorial_user_prompt(array $topic, array $internal, int $min, int $max, string $category): string
{
    $src = '';
    foreach ($topic['sources'] as $i => $s) {
        $src .= "\n[" . ($i + 1) . '] ' . $s['title'] . ' (published ' . $s['date'] . ")\nURL: " . $s['url'] . "\nEXCERPT: " . $s['excerpt'] . "\n";
    }
    $links = '';
    foreach ($internal as $path => $label) {
        $links .= '- /' . $path . ' — ' . $label . "\n";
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
- Body length {$min}-{$max} words (aim for about {$target}); length must come from substance, never filler.
- Angle: what this development concretely means for a school (decisions, costs, risks, workload, parents, staff) and what a school leader should do about it.
- HTML only, no <h1> (the page title is the H1). At least 3 meaningful <h2> sections; <h3> only where it helps. A closing section and a final <h2>Sources</h2> with a <ul> of <a href="…" rel="noopener nofollow" target="_blank"> links to the sources you actually used (exact URLs above).
- Allowed tags: h2 h3 p ul ol li a strong em blockquote table thead tbody tr th td.
- Optional "visual": include ONLY if the sources contain real numbers worth charting or a genuine multi-step process. Otherwise set it to null.

Return JSON with exactly these keys:
{
 "title": "specific, SEO-friendly title (max 70 chars)",
 "seo_title": "max 60 chars, includes the focus keyword",
 "meta_description": "130-155 chars, compelling, includes the focus keyword",
 "focus_keyword": "2-4 words",
 "secondary_keywords": ["3 to 6 phrases"],
 "slug": "lowercase-hyphenated-slug, max 70 chars",
 "excerpt": "1-2 sentence card summary, max 200 chars",
 "image_alt": "descriptive alt text for the featured image, max 120 chars",
 "image_prompt": "one sentence describing the single visual idea that best represents this article (no text, no logos)",
 "visual": null | {"type":"process","title":"...","steps":[{"label":"max 5 words","detail":"max 14 words"}]} | {"type":"chart","title":"...","unit":"%","source_index":1,"data":[{"label":"...","value":0}]},
 "content_html": "the article body HTML"
}
TXT;
}

/* ------------------------------------------------------------------ text helpers */

function aiblog_plain_text(string $html): string
{
    $t = str_replace(['</p>', '</li>', '</h2>', '</h3>', '</td>', '<br>', '<br/>'], ["</p>\n", "</li>\n", "</h2>\n", "</h3>\n", ' ', "\n", "\n"], $html);
    return trim(html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8'));
}

/** @return string[] sentences (rough, good enough for rhythm / repetition statistics) */
function aiblog_sentences(string $text): array
{
    $text = preg_replace('/\s+/u', ' ', $text);
    $parts = preg_split('/(?<=[.!?])\s+(?=[A-Z"“(])/u', (string) $text) ?: [];
    return array_values(array_filter(array_map('trim', $parts), static fn($s) => mb_strlen($s) > 3));
}

function aiblog_cliche_phrases(): array
{
    return ['delve', 'tapestry', 'game-changer', 'game changer', 'revolutioni[sz]e', 'unlock the (?:full )?(?:power|potential)', 'seamless(?:ly)?', 'cutting-edge',
        "it(?:'|’)?s important to note", 'it is important to note', 'in conclusion', 'navigate the complexities', 'pivotal role', 'testament to', 'harness the power',
        'paradigm shift', 'ever-evolving', 'robust solution', 'take .{0,12} to the next level', 'digital landscape', 'in the realm of', 'a myriad of', 'plethora',
        'holistic approach', 'stay ahead of the curve', 'transformative', 'embark on'];
}

function aiblog_generic_intro_patterns(): array
{
    return ["in today(?:'|’)?s (?:fast-paced|digital|modern|ever-changing|rapidly (?:evolving|changing)|technology-driven|competitive)? ?(?:world|landscape|era|age)",
        'in the ever-(?:evolving|changing)', 'in (?:the )?(?:modern|digital) (?:age|era|world)', 'in an increasingly', 'now more than ever', 'more important than ever',
        'it is no secret that', "it(?:'|’)?s no secret", 'when it comes to', 'technology (?:is|has been) (?:rapidly )?(?:changing|transforming|evolving)',
        'in recent years,? (?:technology|artificial intelligence|ai)', 'as technology continues to (?:evolve|advance)', 'the world of education is (?:changing|evolving)'];
}

/**
 * Deterministic writing-quality lint. Heuristic signals only.
 *
 * @return array{score:float,issues:string[],metrics:array<string,mixed>}
 */
function aiblog_style_lint(string $html): array
{
    $text = aiblog_plain_text($html);
    $issues = [];
    $penalty = 0.0;
    $sentences = aiblog_sentences($text);
    $nS = count($sentences);
    $metrics = ['sentences' => $nS];

    // 1. repeated sentence openers (first two words)
    if ($nS >= 8) {
        $open = [];
        foreach ($sentences as $s) {
            $w = preg_split('/\s+/u', mb_strtolower(preg_replace('/[^\p{L}\p{N}\s\'-]/u', '', $s)));
            $key = implode(' ', array_slice($w, 0, 2));
            if ($key !== '') {
                $open[$key] = ($open[$key] ?? 0) + 1;
            }
        }
        arsort($open);
        foreach (array_slice($open, 0, 3, true) as $k => $c) {
            if ($c >= 4 && $c / $nS >= 0.12) {
                $issues[] = "Repetitive sentence openers: \"{$k}…\" starts $c sentences — vary how sentences begin.";
                $penalty += 1.2;
            }
        }
    }

    // 2. repeated paragraph openers
    preg_match_all('#<p>(.*?)</p>#is', $html, $pm);
    $paras = array_values(array_filter(array_map(static fn($p) => trim(strip_tags($p)), $pm[1]), static fn($p) => mb_strlen($p) > 40));
    $metrics['paragraphs'] = count($paras);
    if (count($paras) >= 6) {
        $po = [];
        foreach ($paras as $p) {
            $w = preg_split('/\s+/u', mb_strtolower($p));
            $k = implode(' ', array_slice($w, 0, 3));
            $po[$k] = ($po[$k] ?? 0) + 1;
        }
        arsort($po);
        $k = (string) array_key_first($po);
        if ($po[$k] >= 3) {
            $issues[] = "Several paragraphs begin with the same words (\"{$k}…\", {$po[$k]} times).";
            $penalty += 1.0;
        }
    }

    // 3. repeated phrases (5-grams, content words)
    $words = preg_split('/\s+/u', mb_strtolower(preg_replace('/[^\p{L}\p{N}\s\'-]/u', ' ', $text))) ?: [];
    $words = array_values(array_filter($words, static fn($w) => $w !== ''));
    $grams = [];
    for ($i = 0, $n = count($words) - 4; $i < $n; $i++) {
        $g = implode(' ', array_slice($words, $i, 5));
        $grams[$g] = ($grams[$g] ?? 0) + 1;
    }
    $rep = array_filter($grams, static fn($c) => $c >= 3);
    $metrics['repeated_phrases'] = count($rep);
    if (count($rep) >= 3) {
        arsort($rep);
        $ex = array_slice(array_keys($rep), 0, 2);
        $issues[] = 'Repeated wording: "' . implode('", "', $ex) . '" recur several times — say it once, then move on.';
        $penalty += min(3.0, 0.5 * count($rep));
    }

    // 4. generic introduction
    $first = $paras[0] ?? mb_substr($text, 0, 400);
    $introHit = false;
    foreach (aiblog_generic_intro_patterns() as $re) {
        if (preg_match('/' . $re . '/iu', mb_substr($first, 0, 300))) {
            $introHit = true;
            break;
        }
    }
    $metrics['generic_intro'] = $introHit;
    if ($introHit) {
        $issues[] = 'The introduction opens with a generic stock phrase. Open with the concrete situation, a scenario or a fact from the source.';
        $penalty += 2.0;
    }

    // 5. cliché density (a couple is fine — it is only flagged when it adds up)
    $hits = 0;
    $found = [];
    foreach (aiblog_cliche_phrases() as $re) {
        if (preg_match_all('/' . $re . '/iu', $text, $mm)) {
            $hits += count($mm[0]);
            $found[] = $mm[0][0];
        }
    }
    $metrics['cliches'] = $hits;
    if ($hits > 2) {
        $issues[] = "Too many stock phrases ($hits): " . implode(', ', array_slice(array_unique($found), 0, 5)) . '. Replace with specific wording.';
        $penalty += min(3.0, 0.6 * ($hits - 2));
    }

    // 6. uniform rhythm
    if ($nS >= 14) {
        $lens = array_map(static fn($s) => count(preg_split('/\s+/u', $s)), $sentences);
        $mean = array_sum($lens) / $nS;
        $sd = sqrt(array_sum(array_map(static fn($l) => ($l - $mean) ** 2, $lens)) / $nS);
        $metrics['sentence_sd'] = round($sd, 1);
        if ($sd < 4.0) {
            $issues[] = 'Sentence length is monotonous; mix short and long sentences.';
            $penalty += 0.8;
        }
    }

    // 7. hedgy filler
    $filler = preg_match_all('/\b(?:very|really|extremely|incredibly|truly|highly|absolutely)\b/i', $text);
    if ($filler > 12) {
        $issues[] = 'Too many intensifiers (very, really, extremely…); let facts carry the emphasis.';
        $penalty += 0.6;
    }

    return ['score' => round(max(0.0, 10.0 - $penalty), 1), 'issues' => $issues, 'metrics' => $metrics];
}

/* ------------------------------------------------------------------ structure */

/**
 * Soft structural review (hard failures live in aiblog_validate_article).
 *
 * @return array{score:float,issues:string[]}
 */
function aiblog_structure_check(array $a): array
{
    $html = (string) $a['content_html'];
    $issues = [];
    $penalty = 0.0;
    preg_match_all('#<h2[^>]*>(.*?)</h2>#is', $html, $hm);
    $h2 = array_map(static fn($t) => trim(strip_tags($t)), $hm[1]);
    $body = array_values(array_filter($h2, static fn($t) => !preg_match('/^sources?$/i', $t)));
    foreach ($body as $t) {
        if (preg_match('/^(introduction|overview|summary|background|intro)$/i', $t)) {
            $issues[] = "Heading \"$t\" is generic; make it say something specific.";
            $penalty += 0.7;
        }
    }
    if (count($h2) !== count(array_unique(array_map('mb_strtolower', $h2)))) {
        $issues[] = 'Duplicate section headings.';
        $penalty += 1.0;
    }
    if (preg_match('#</h2>\s*<h2#i', $html)) {
        $issues[] = 'A section heading is immediately followed by another heading (empty section).';
        $penalty += 1.0;
    }
    $listWords = 0;
    if (preg_match_all('#<li>(.*?)</li>#is', $html, $lm)) {
        $listWords = aiblog_word_count(implode(' ', $lm[1]));
    }
    $total = max(1, aiblog_word_count($html));
    if ($listWords / $total > 0.40) {
        $issues[] = 'The article is list-heavy; write connected prose and keep bullets for true lists.';
        $penalty += 1.2;
    }
    preg_match_all('#<p>(.*?)</p>#is', $html, $pm);
    foreach ($pm[1] as $p) {
        if (aiblog_word_count($p) > 190) {
            $issues[] = 'A paragraph is far too long for comfortable reading; split it.';
            $penalty += 0.6;
            break;
        }
    }
    if (preg_match('#<table#i', $html) && !preg_match('#<th#i', $html)) {
        $issues[] = 'A table has no header cells.';
        $penalty += 0.5;
    }
    $intro = aiblog_word_count((string) (preg_split('#<h2#i', $html)[0] ?? ''));
    if ($intro > 0 && $intro < 40) {
        $issues[] = 'Introduction is too thin to set up the article.';
        $penalty += 0.8;
    }
    $closing = $body ? end($body) : '';
    $metrics = ['h2' => count($h2), 'closing' => $closing];
    return ['score' => round(max(0.0, 10.0 - $penalty), 1), 'issues' => $issues, 'metrics' => $metrics];
}

/** Heading text of the closing section (last H2 that is not "Sources"), or ''. */
function aiblog_closing_heading(string $html): string
{
    preg_match_all('#<h2[^>]*>(.*?)</h2>#is', $html, $m);
    $h = array_values(array_filter(array_map(static fn($t) => trim(strip_tags($t)), $m[1]), static fn($t) => !preg_match('/^sources?$|^references?$/i', $t)));
    return $h ? (string) end($h) : '';
}

/* ------------------------------------------------------------------ source verification */

/**
 * Check the article against its research sources.
 * status: verified | partial | failed.
 *
 * @return array{status:string,issues:string[],unsupported_figures:string[],cited:int}
 */
function aiblog_source_check(array $a, array $topic): array
{
    $html = (string) $a['content_html'];
    $issues = [];
    $srcText = '';
    foreach ($topic['sources'] as $s) {
        $srcText .= ' ' . ($s['title'] ?? '') . ' ' . ($s['excerpt'] ?? '') . ' ' . ($s['date'] ?? '');
    }
    $srcText = html_entity_decode($srcText, ENT_QUOTES, 'UTF-8');
    $norm = static fn($x) => preg_replace('/[\s,]+/', '', mb_strtolower($x));
    $srcNorm = $norm($srcText);

    $cited = 0;
    preg_match_all('#<a href="(https?://[^"]+)"#i', $html, $am);
    $allowed = array_map(static fn($s) => rtrim($s['url'], '/'), $topic['sources']);
    $used = [];
    foreach ($am[1] as $u) {
        $u = rtrim(html_entity_decode($u), '/');
        if (in_array($u, $allowed, true) && !in_array($u, $used, true)) {
            $used[] = $u;
        }
    }
    $cited = count($used);
    if ($cited < 1) {
        $issues[] = 'No verified source link is cited.';
    }
    if (!preg_match('#<h2[^>]*>\s*sources?\s*</h2>#i', $html)) {
        $issues[] = 'Missing "Sources" section.';
    }

    // figures that look like facts must exist in the sources
    $body = aiblog_plain_text(preg_replace('#<h2[^>]*>\s*sources?\s*</h2>.*$#is', '', $html));
    $unsupported = [];
    $year = (int) date('Y');
    if (preg_match_all('/\$\s?\d[\d,]*(?:\.\d+)?(?:\s?(?:million|billion|m|bn))?|\b\d[\d,]*(?:\.\d+)?\s?(?:%|percent|per cent)|\b\d{1,3}(?:,\d{3})+\b|\b(?:19|20)\d{2}\b|\b\d{2,}(?:\.\d+)?\s?(?:million|billion|thousand|students|schools|teachers|countries)\b/iu', $body, $nm)) {
        foreach (array_unique($nm[0]) as $fig) {
            $f = trim($fig);
            if (preg_match('/^(19|20)\d{2}$/', $f) && abs((int) $f - $year) <= 1) {
                continue;                                    // current/adjacent year: allowed
            }
            $core = $norm(preg_replace('/\s?(percent|per cent)$/i', '%', $f));
            if ($core !== '' && !str_contains($srcNorm, $core)) {
                // illustrative scenarios ("a 600-student school") are not factual claims
                if (preg_match('/' . preg_quote($f, '/') . '[\s-]*(?:student|pupil|teacher|staff|campus|branch|class|user)s?\b/iu', $body) && !preg_match('/%|\$/', $f)) {
                    continue;
                }
                $unsupported[] = $f;
            }
        }
    }
    $unsupported = array_slice(array_values(array_unique($unsupported)), 0, 8);
    if ($unsupported) {
        $issues[] = 'Figures/dates not found in the sources: ' . implode(', ', $unsupported) . ' — remove them or rephrase without the number.';
    }

    // quotations must be verbatim from a source
    $badQuotes = [];
    $bodyForQuotes = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
    if (preg_match_all('/["“]([^"”]{40,300})["”]/u', $bodyForQuotes, $qm)) {
        foreach ($qm[1] as $q) {
            if (!str_contains(preg_replace('/\s+/', ' ', mb_strtolower($srcText)), preg_replace('/\s+/', ' ', mb_strtolower(trim($q))))) {
                $badQuotes[] = mb_substr($q, 0, 60) . '…';
            }
        }
    }
    if ($badQuotes) {
        $issues[] = 'Quotation(s) not found verbatim in any source: ' . implode(' | ', array_slice($badQuotes, 0, 2)) . ' — remove or paraphrase without quote marks.';
    }

    $status = 'verified';
    if ($cited < 1 || $badQuotes || count($unsupported) > 2 || !preg_match('#<h2[^>]*>\s*sources?\s*</h2>#i', $html)) {
        $status = 'failed';
    } elseif ($unsupported) {
        $status = 'partial';
    }
    return ['status' => $status, 'issues' => $issues, 'unsupported_figures' => $unsupported, 'cited' => $cited];
}

/* ------------------------------------------------------------------ SEO (deterministic) */

/** @return array{score:float,issues:string[]} */
function aiblog_seo_score(array $a): array
{
    $issues = [];
    $p = 0.0;
    $kw = mb_strtolower(trim((string) $a['focus_keyword']));
    $tl = mb_strlen($a['title']);
    if ($tl > 70) { $issues[] = 'Title longer than 70 characters.'; $p += 1; }
    if (mb_strlen($a['seo_title']) > 60) { $issues[] = 'SEO title longer than 60 characters.'; $p += 0.5; }
    $ml = mb_strlen($a['meta_description']);
    if ($ml < 110 || $ml > 160) { $issues[] = "Meta description length ($ml) outside 110-160."; $p += 1; }
    if ($kw !== '') {
        if (!str_contains(mb_strtolower($a['title'] . ' ' . $a['seo_title']), $kw)) { $issues[] = 'Focus keyword missing from title/SEO title.'; $p += 1.5; }
        if (!str_contains(mb_strtolower($a['meta_description']), $kw)) { $issues[] = 'Focus keyword missing from meta description.'; $p += 1; }
        $first = mb_strtolower(mb_substr(aiblog_plain_text((string) (preg_split('#<h2#i', $a['content_html'])[0] ?? '')), 0, 600));
        if ($first !== '' && !str_contains($first, $kw) && count(array_intersect(aiblog_tokens($kw), aiblog_tokens($first))) < 1) {
            $issues[] = 'Focus keyword not reflected in the introduction.'; $p += 0.8;
        }
    }
    if (empty($a['secondary_keywords'])) { $issues[] = 'No secondary keywords.'; $p += 0.5; }
    return ['score' => round(max(0.0, 10.0 - $p), 1), 'issues' => $issues];
}

/* ------------------------------------------------------------------ AI editorial review */

function aiblog_review_dimensions(): array
{
    return ['naturalness', 'tone', 'repetition', 'factual_consistency', 'readability', 'introduction', 'headings', 'conclusion', 'seo', 'source_accuracy'];
}

/**
 * Ask an AI editor to review the draft. Returns null when no reviewer is
 * available or its answer is unusable (status "skipped" — never a pass claim).
 *
 * @return array{scores:array<string,float>,issues:string[],instructions:string,verdict:string,provider:string}|null
 */
function aiblog_editorial_review(array $a, array $topic, ?int $jobId, string $provider = ''): ?array
{
    if (aiblog_setting('editorial_review') !== '1') {
        return null;
    }
    $rp = aiblog_setting('review_provider');
    if ($rp === '' || !aiblog_provider_usable($rp)) {
        $rp = $provider !== '' && aiblog_provider_usable($provider) ? $provider : aiblog_setting('primary_provider');
    }
    if (!aiblog_provider_usable($rp)) {
        return null;
    }
    $src = '';
    foreach ($topic['sources'] as $i => $s) {
        $src .= '[' . ($i + 1) . '] ' . $s['title'] . ' — ' . $s['url'] . "\n" . mb_substr((string) $s['excerpt'], 0, 1500) . "\n\n";
    }
    $dims = implode(', ', aiblog_review_dimensions());
    $system = 'You are an exacting managing editor at a respected technology publication. You judge writing quality honestly and never inflate scores. Reply with one JSON object only.';
    $user = "SOURCES:\n{$src}\nARTICLE TITLE: {$a['title']}\nMETA DESCRIPTION: {$a['meta_description']}\nARTICLE HTML:\n" . mb_substr((string) $a['content_html'], 0, 14000)
        . "\n\nReview the article as an editor. Score each dimension 1-10 (10 = publishable as is; be strict): {$dims}.\n"
        . "- naturalness: reads like an experienced human writer; no filler or formulaic AI phrasing\n- tone: professional, calm, not hyped\n- repetition: low repetition of ideas/phrases\n"
        . "- factual_consistency: claims supported by SOURCES, nothing invented\n- readability: clear, well paced\n- introduction: concrete, engaging, not generic\n- headings: specific and useful\n"
        . "- conclusion: meaningful, actionable\n- seo: title/meta/keyword use appropriate and natural\n- source_accuracy: sources cited correctly and fairly\n"
        . 'Return {"scores":{"naturalness":0,...},"issues":["specific problems, quoting the offending text briefly"],"revision_instructions":"concrete instructions for the rewrite","verdict":"pass|revise"}. '
        . 'Do not mention AI detectors.';
    try {
        $res = aiblog_text($rp, $system, $user, $jobId, 1800);
        $d = aiblog_parse_json($res['text']);
    } catch (Throwable $e) {
        aiblog_log_call($jobId, $rp, 'editorial', null, false, null, 0, null, null, 1, 'Editorial review skipped: ' . aiblog_redact($e->getMessage()));
        return null;
    }
    $scores = [];
    foreach (aiblog_review_dimensions() as $k) {
        $v = $d['scores'][$k] ?? null;
        if (!is_numeric($v)) {
            aiblog_log_call($jobId, $rp, 'editorial', null, false, 200, 0, null, null, 1, 'Editorial review skipped: malformed scores (' . $k . ' missing).');
            return null;
        }
        $scores[$k] = (float) max(1, min(10, (float) $v));
    }
    return [
        'scores' => $scores,
        'issues' => array_slice(array_map(static fn($x) => mb_substr(trim((string) $x), 0, 300), (array) ($d['issues'] ?? [])), 0, 8),
        'instructions' => mb_substr(trim((string) ($d['revision_instructions'] ?? '')), 0, 1500),
        'verdict' => (($d['verdict'] ?? '') === 'pass') ? 'pass' : 'revise',
        'provider' => $rp,
    ];
}

/* ------------------------------------------------------------------ quality scoring */

/**
 * Combine every signal into 0-10 dimension scores and a pass/fail decision.
 *
 * @return array{overall:float,dimensions:array<string,float>,passed:bool,blockers:string[],issues:string[],lint:array,structure:array,source:array,seo:array,review:?array,review_status:string}
 */
function aiblog_quality_evaluate(array $a, array $topic, ?array $review): array
{
    $lint = aiblog_style_lint((string) $a['content_html']);
    $struct = aiblog_structure_check($a);
    $source = aiblog_source_check($a, $topic);
    $seo = aiblog_seo_score($a);
    $rs = $review['scores'] ?? null;
    $avg = static fn(array $xs) => array_sum($xs) / max(1, count($xs));

    $natural = $rs ? $avg([$lint['score'], $rs['naturalness'], $rs['repetition']]) : $lint['score'];
    $tone = $rs ? $avg([$rs['tone'], $rs['readability']]) : min(10.0, $lint['score'] + 0.5);
    $words = (int) ($a['word_count'] ?? aiblog_word_count((string) $a['content_html']));
    $depth = min(10.0, 4.0 + 6.0 * min(1.0, $words / 1100)) - (count($struct['issues']) * 0.4);
    $depth = max(0.0, $rs ? $avg([$depth, $rs['headings'], $rs['conclusion'], $rs['introduction']]) : $depth);
    $reliab = $source['status'] === 'verified' ? 9.5 : ($source['status'] === 'partial' ? 6.5 : 2.5);
    $reliab = $rs ? $avg([$reliab, $rs['factual_consistency'], $rs['source_accuracy']]) : $reliab;
    $useful = $rs ? $avg([$depth, $rs['introduction'], $rs['conclusion']]) : $avg([$depth, $struct['score']]);
    $seoS = $rs ? $avg([$seo['score'], $rs['seo']]) : $seo['score'];

    $dims = [
        'originality_usefulness' => round($useful, 1),
        'research_reliability' => round($reliab, 1),
        'writing_naturalness' => round($natural, 1),
        'tone' => round($tone, 1),
        'depth' => round($depth, 1),
        'seo' => round($seoS, 1),
    ];
    $overall = round(array_sum($dims) / count($dims), 1);

    $min = (float) aiblog_setting('min_quality_score');
    $blockers = [];
    if ($overall < $min) {
        $blockers[] = "Overall text quality $overall is below the threshold $min.";
    }
    if ($source['status'] === 'failed') {
        $blockers[] = 'Source verification failed.';
    }
    foreach ($dims as $k => $v) {
        if ($v < 5.0) {
            $blockers[] = "Dimension \"$k\" scored only $v.";
        }
    }
    if ($review && $review['verdict'] === 'revise' && $overall < $min + 1.0) {
        $blockers[] = 'The AI editor still recommends revision.';
    }
    $issues = array_merge($lint['issues'], $struct['issues'], $source['issues'], $seo['issues'], $review['issues'] ?? []);
    return [
        'overall' => $overall, 'dimensions' => $dims, 'passed' => !$blockers, 'blockers' => $blockers, 'issues' => $issues,
        'lint' => $lint, 'structure' => $struct, 'source' => $source, 'seo' => $seo, 'review' => $review,
        'review_status' => $review ? ($review['verdict'] === 'pass' ? 'passed' : 'revise') : 'skipped',
    ];
}

/* ------------------------------------------------------------------ revision */

/**
 * Ask the writer model to rewrite the article against concrete feedback.
 * Returns the validated revised article, or throws.
 */
function aiblog_revise_article(array $a, array $topic, array $eval, int $min, int $max, ?int $jobId, ?string &$used = null): array
{
    $feedback = array_slice(array_values(array_unique($eval['issues'])), 0, 12);
    $instr = trim((string) ($eval['review']['instructions'] ?? ''));
    $src = '';
    foreach ($topic['sources'] as $i => $s) {
        $src .= '[' . ($i + 1) . '] ' . $s['title'] . "\nURL: " . $s['url'] . "\nEXCERPT: " . mb_substr((string) $s['excerpt'], 0, 1800) . "\n";
    }
    $internal = '';
    foreach (aiblog_internal_pages() as $path => $label) {
        $internal .= '- /' . $path . ' — ' . $label . "\n";
    }
    $user = "Revise this EduPortal blog article as its editor. Keep what works; fix the problems below. Keep the topic, URL-safe slug and every verified fact; do not add facts that are not in the SOURCES.\n\n"
        . "PROBLEMS TO FIX:\n- " . implode("\n- ", $feedback ?: ['General polish: more specific, less formulaic, more varied sentence openings.']) . "\n"
        . ($instr !== '' ? "\nEDITOR'S INSTRUCTIONS:\n{$instr}\n" : '')
        . "\nSOURCES:\n{$src}\nINTERNAL PAGES:\n{$internal}\n"
        . "CURRENT ARTICLE JSON:\n" . json_encode(array_intersect_key($a, array_flip(['title', 'seo_title', 'meta_description', 'focus_keyword', 'secondary_keywords', 'slug', 'excerpt', 'image_alt', 'image_prompt', 'visual', 'content_html'])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        . "\n\nRequirements: body {$min}-{$max} words, same HTML rules, a closing section and a final Sources section with the exact source URLs. Return the complete revised article as the same JSON object only.";
    $res = aiblog_text_with_fallback(aiblog_editorial_system_prompt(), $user, $jobId, $used, 9000);
    $b = aiblog_parse_json($res['text']);
    $b['slug'] = $a['slug'];                                  // URL never drifts between revisions
    return aiblog_validate_article($b, $topic, $min, $max);
}

/**
 * Full editorial pass: evaluate → (revise → evaluate)* → decision.
 *
 * @return array{article:array,eval:array,revisions:int,status:string,review_status:string,log:string[]}
 */
function aiblog_editorial_run(array $article, array $topic, int $min, int $max, ?int $jobId, string $writer): array
{
    $maxRev = max(0, min(4, (int) aiblog_setting('max_revisions')));
    $log = [];
    $rev = 0;
    $review = aiblog_editorial_review($article, $topic, $jobId, $writer);
    $eval = aiblog_quality_evaluate($article, $topic, $review);
    $log[] = "Evaluation 0: {$eval['overall']} (" . ($eval['passed'] ? 'pass' : 'needs revision') . '; review ' . $eval['review_status'] . ')';
    while (!$eval['passed'] && $rev < $maxRev && aiblog_setting('editorial_review') === '1') {
        $rev++;
        try {
            $used = $writer;
            $revised = aiblog_revise_article($article, $topic, $eval, $min, $max, $jobId, $used);
        } catch (Throwable $e) {
            $log[] = "Revision $rev failed: " . aiblog_redact($e->getMessage());
            aiblog_log_call($jobId, $writer, 'revision', null, false, 200, 0, null, null, $rev, 'Revision rejected: ' . aiblog_redact($e->getMessage()));
            break;
        }
        $newReview = aiblog_editorial_review($revised, $topic, $jobId, $writer);
        $newEval = aiblog_quality_evaluate($revised, $topic, $newReview);
        $log[] = "Evaluation $rev: {$newEval['overall']} (" . ($newEval['passed'] ? 'pass' : 'needs revision') . ')';
        if ($newEval['overall'] >= $eval['overall'] || $newEval['passed']) {      // never accept a regression
            $article = $revised;
            $eval = $newEval;
        } else {
            $log[] = 'Revision scored lower than the previous version and was discarded.';
        }
    }
    $status = $eval['passed'] ? ($rev > 0 ? 'revised' : 'passed') : 'failed';
    return ['article' => $article, 'eval' => $eval, 'revisions' => $rev, 'status' => $status, 'review_status' => $eval['review_status'], 'log' => $log];
}

/* ------------------------------------------------------------------ inline visual */

/**
 * Render the optional "visual" object as an escaped, self-contained figure.
 * Returns '' when the data is missing, unsupported by the sources, or unsafe.
 */
function aiblog_render_visual($v, array $topic): string
{
    if (!is_array($v) || empty($v['type'])) {
        return '';
    }
    $e = static fn($s) => htmlspecialchars(trim((string) $s), ENT_QUOTES, 'UTF-8');
    $title = mb_substr(trim(strip_tags((string) ($v['title'] ?? ''))), 0, 90);
    if ($title === '') {
        return '';
    }
    $wrapStart = '<figure style="margin:28px 0;padding:20px 22px;border:1px solid #e3e8ef;border-radius:14px;background:#f8fafc">';
    $cap = '<figcaption style="font-weight:700;color:#0f1419;margin-bottom:14px">' . $e($title) . '</figcaption>';
    if ($v['type'] === 'process') {
        $steps = array_values(array_filter((array) ($v['steps'] ?? []), static fn($s) => is_array($s) && trim((string) ($s['label'] ?? '')) !== ''));
        if (count($steps) < 3 || count($steps) > 6) {
            return '';
        }
        $h = $wrapStart . $cap . '<ol style="list-style:none;margin:0;padding:0;display:grid;gap:10px">';
        foreach ($steps as $i => $s) {
            $h .= '<li style="display:flex;gap:12px;align-items:flex-start"><span style="flex:0 0 28px;height:28px;border-radius:50%;background:#f28c28;color:#fff;font-weight:700;text-align:center;line-height:28px">' . ($i + 1)
                . '</span><span><strong>' . $e(mb_substr(strip_tags((string) $s['label']), 0, 50)) . '</strong>'
                . (!empty($s['detail']) ? ' — ' . $e(mb_substr(strip_tags((string) $s['detail']), 0, 120)) : '') . '</span></li>';
        }
        return $h . '</ol></figure>';
    }
    if ($v['type'] === 'chart') {
        $data = array_values(array_filter((array) ($v['data'] ?? []), static fn($d) => is_array($d) && isset($d['label']) && isset($d['value']) && is_numeric($d['value']) && (float) $d['value'] >= 0));
        if (count($data) < 2 || count($data) > 8) {
            return '';
        }
        $srcText = '';
        foreach ($topic['sources'] as $s) {
            $srcText .= ' ' . ($s['title'] ?? '') . ' ' . ($s['excerpt'] ?? '');
        }
        $srcNorm = preg_replace('/[\s,]+/', '', $srcText);
        foreach ($data as $d) {                                 // every plotted number must exist in a source
            $num = rtrim(rtrim(number_format((float) $d['value'], 2, '.', ''), '0'), '.');
            if (!preg_match('/(?<![\d.])' . preg_quote($num, '/') . '(?![\d])/', $srcNorm)) {
                return '';
            }
        }
        $max = max(array_map(static fn($d) => (float) $d['value'], $data)) ?: 1;
        $unit = mb_substr(strip_tags((string) ($v['unit'] ?? '')), 0, 12);
        $h = $wrapStart . $cap;
        foreach ($data as $d) {
            $pct = max(2, (int) round((float) $d['value'] / $max * 100));
            $val = rtrim(rtrim(number_format((float) $d['value'], 2, '.', ''), '0'), '.');
            $h .= '<div style="margin:8px 0"><div style="display:flex;justify-content:space-between;font-size:.92rem"><span>' . $e(mb_substr(strip_tags((string) $d['label']), 0, 60)) . '</span><strong>' . $e($val . $unit) . '</strong></div>'
                . '<div style="height:12px;background:#e3e8ef;border-radius:6px"><div style="height:12px;width:' . $pct . '%;background:#f28c28;border-radius:6px"></div></div></div>';
        }
        $idx = (int) ($v['source_index'] ?? 0);
        if ($idx >= 1 && isset($topic['sources'][$idx - 1])) {
            $h .= '<div style="margin-top:8px;font-size:.82rem;color:#5b6575">Source: ' . $e($topic['sources'][$idx - 1]['title']) . '</div>';
        }
        return $h . '</figure>';
    }
    return '';
}

/** Insert a rendered figure before the second H2 (after the opening section). */
function aiblog_insert_visual(string $html, string $figure): string
{
    if ($figure === '') {
        return $html;
    }
    $pos = -1;
    $n = 0;
    $off = 0;
    while (preg_match('#<h2\b#i', $html, $mm, PREG_OFFSET_CAPTURE, $off)) {
        $off = $mm[0][1] + 3;
        if (++$n === 2) {
            $pos = $mm[0][1];
            break;
        }
    }
    return $pos < 0 ? $html : substr($html, 0, $pos) . $figure . substr($html, $pos);
}
