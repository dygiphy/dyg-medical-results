<?php
/**
 * HealthVault - AI Analysis API
 *
 * POST api/analyse.php
 *
 * Body (JSON):
 *   { "blood_test_id": null }        - Analyse full history
 *   { "force_refresh": true }        - Bypass cache
 *
 * Returns:
 *   { "success": true, "analysis": "...", "cached": false, "tokens": 1234 }
 *
 * @package HealthVault
 */

header('Content-Type: application/json; charset=utf-8');

define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/includes/auth-init.php';
require_once APP_ROOT . '/includes/require-auth.php';
require_once APP_ROOT . '/includes/db.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/AIApiClient.php';

$db     = getDb();
$userId = (int) $authUser['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

requireApiCsrf();

$body         = json_decode(file_get_contents('php://input'), true);
$forceRefresh = !empty($body['force_refresh']);
$exportPrompt = !empty($body['export_prompt']);
$medicalContext = sanitizeMedicalContext($body['medical_context'] ?? '');
$selectedModel = sanitizeAnalysisModel($body['model'] ?? AI_MODEL);
$thinkingLevel = sanitizeThinkingLevel($body['thinking_level'] ?? 'standard');
$type         = 'history';

try {
    set_time_limit(360);

    // ─── Build prompt ────────────────────────────────────────────────
    $allTests = getBloodTestList($db, $userId);
    $reportPrompt = buildReportPrompt($allTests, $db, $medicalContext, $thinkingLevel);
    $systemPrompt = $reportPrompt['system'];
    $userPrompt = $reportPrompt['prompt'];

    if ($exportPrompt) {
        echo json_encode([
            'success'        => true,
            'analysis_type'  => $type,
            'model'          => $selectedModel,
            'thinking_level' => $thinkingLevel,
            'system_prompt'  => $systemPrompt,
            'prompt'         => $userPrompt,
        ]);
        exit;
    }

    if (!checkAiRateLimit($db, $userId)) {
        http_response_code(429);
        echo json_encode(['success' => false, 'error' => 'Rate limit reached. Please wait before requesting another analysis.']);
        exit;
    }

    $hash = hash('sha256', implode("\n", [$selectedModel, $thinkingLevel, $systemPrompt, $userPrompt]));

    // ─── Check cache ─────────────────────────────────────────────────
    if (!$forceRefresh) {
        $cached = getCachedAnalysis($db, $hash);
        if ($cached) {
            echo json_encode([
                'success'   => true,
                'analysis'  => $cached['response_text'],
                'cached'    => true,
                'tokens'    => (int) $cached['tokens_used'],
                'cost_usd'  => isset($cached['cost_usd']) ? (float) $cached['cost_usd'] : null,
                'model'     => $cached['model_name'] ?? null,
            ]);
            exit;
        }
    }

    // ─── Call AI API ─────────────────────────────────────────────────
    $client = new AIApiClient([
        'api_key' => AI_API_KEY,
        'timeout' => 330,
    ]);

    $response = $client->prompt([
        'model'       => $selectedModel,
        'system'      => $systemPrompt,
        'prompt'      => $userPrompt,
    ]);

    $analysisText = $response['content'] ?? 'No analysis available.';
    $tokens       = (int) ($response['usage']['total_tokens'] ?? $response['tokens']['total'] ?? 0);
    $costUsd      = isset($response['cost']['total_usd'])
        ? (float) $response['cost']['total_usd']
        : (isset($response['cost_summary']['total_usd']) ? (float) $response['cost_summary']['total_usd'] : null);
    $modelUsed    = $response['model'] ?? $selectedModel;

    // ─── Cache the result ─────────────────────────────────────────
    saveAnalysis($db, $userId, null, $type, $hash, $analysisText, $tokens, $modelUsed, $costUsd);

    echo json_encode([
        'success'   => true,
        'analysis'  => $analysisText,
        'cached'    => false,
        'tokens'    => $tokens,
        'cost_usd'  => $costUsd,
        'model'     => $modelUsed,
    ]);

} catch (AIApiRateLimitException $e) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => 'AI service is currently busy. Please try again in a moment.']);
} catch (Exception $e) {
    http_response_code(500);
    $msg = APP_DEBUG ? $e->getMessage() : 'AI analysis failed. Please try again.';
    echo json_encode(['success' => false, 'error' => $msg]);
}

// ─── Prompt builders ──────────────────────────────────────────────────

/**
 * Normalise optional medical history and health context for AI prompts.
 *
 * @param mixed $value Raw request value.
 * @return string Sanitised context text.
 */
function sanitizeMedicalContext($value): string
{
    if (!is_string($value)) {
        return '';
    }

    $context = trim(str_replace(["\r\n", "\r"], "\n", $value));
    $context = preg_replace("/\n{3,}/", "\n\n", $context) ?? '';

    if (function_exists('mb_substr')) {
        return mb_substr($context, 0, 4000);
    }

    return substr($context, 0, 4000);
}

/**
 * Validate a requested analysis model against models supported for text reports.
 *
 * @param mixed $value Raw request value.
 * @return string Safe model ID.
 */
function sanitizeAnalysisModel($value): string
{
    $model = is_string($value) ? trim($value) : '';
    $allowedModels = [
        'gpt-5.5',
        'gpt-5.5-pro',
        'gemini-3.5-flash',
        'gemini-3.1-pro',
        'claude-sonnet-4-6',
        'claude-opus-4-8',
    ];

    return in_array($model, $allowedModels, true) ? $model : AI_MODEL;
}

/**
 * Validate a requested report thinking level.
 *
 * @param mixed $value Raw request value.
 * @return string Safe thinking level.
 */
function sanitizeThinkingLevel($value): string
{
    $level = is_string($value) ? trim($value) : '';
    $allowedLevels = ['fast', 'standard', 'deep'];

    return in_array($level, $allowedLevels, true) ? $level : 'standard';
}

/**
 * Build the full-history report prompt.
 *
 * @param array  $allTests
 * @param PDO    $db
 * @param string $medicalContext
 * @param string $thinkingLevel
 * @return array{system:string,prompt:string}
 */
function buildReportPrompt(array $allTests, PDO $db, string $medicalContext, string $thinkingLevel): array
{
    $systemLines = [
        "You are an experienced GP and pathologist explaining blood test results to the patient in plain English.",
        "Write in a calm, practical, patient-friendly style, speaking directly to the patient.",
        "Use clear markdown-style headings (##).",
        "Avoid medical jargon where possible. If a medical term is useful, explain it briefly in everyday language.",
        "Do not diagnose, prescribe treatment, or present unsupported possibilities as facts.",
        "Frame likely explanations and next steps as discussion points for the patient's doctor.",
    ];

    if ($thinkingLevel === 'fast') {
        $systemLines[] = "Use a concise reasoning pass.";
    } elseif ($thinkingLevel === 'deep') {
        $systemLines[] = "Use a deep reasoning pass.";
    } else {
        $systemLines[] = "Use a balanced reasoning pass.";
    }

    $promptLines = [
        "Please analyse the following full blood test history as a plain-English report for the patient.",
        "Prioritise positive, reactive, detected, out-of-range, persistently abnormal, clearly worsening, or otherwise clinically important changes.",
        "Look for useful diagnostic patterns across related results and over time, including possible inflammation, liver or gallbladder strain, kidney function changes, blood sugar or cholesterol risk, thyroid changes, iron/B12/folate issues, infection or immunity patterns, medication effects, or links with the patient's health history.",
        "Mention normal, stable, or improving results only when they are meaningfully reassuring or help explain an abnormal result.",
        "Do not write an exhaustive marker-by-marker report. Do not pad the report with generic health advice.",
        "",
        "Please structure your response with the following sections:",
        "## At a Glance",
        "Give 3-5 short bullets covering the results most likely to matter to the patient.",
        "## Results to Follow Up",
        "Cover only positive/reactive/detected results, out-of-range results, ongoing abnormalities, worsening trends, or important changes. For each item, explain what was seen, common reasons it can happen, and one practical next step to discuss with the doctor.",
        "## How the Results Fit Together",
        "Explain any useful links between related results and the patient's medical history/context in plain English. Only include links supported by the data, and clearly say when something is only a possibility.",
        "## Reassuring Signs",
        "Briefly mention normal, stable, or improving areas that meaningfully reduce concern. Use 2-4 bullets.",
        "## Questions for Your Doctor",
        "Give a short prioritised checklist of follow-up questions, repeat tests, or checks to ask about. Avoid broad lifestyle advice unless it directly follows from the results.",
        "## Important Note",
    ];

    if ($thinkingLevel === 'fast') {
        $promptLines[] = "Aim for 350-500 words.";
    } elseif ($thinkingLevel === 'deep') {
        $promptLines[] = "Aim for 750-1000 words.";
    } else {
        $promptLines[] = "Aim for 500-750 words.";
    }

    $promptLines[] = "";
    $promptLines[] = "RESULTS PROVIDED FOR ANALYSIS:";
    $promptLines[] = "";
    $promptLines[] = "Number of tests: " . count($allTests);

    if ($medicalContext !== '') {
        $promptLines[] = "";
        $promptLines[] = "MEDICAL HISTORY AND HEALTH CONTEXT PROVIDED BY THE PATIENT:";
        $promptLines[] = $medicalContext;
        $promptLines[] = "";
        $promptLines[] = "Use this context to interpret patterns and suggest discussion points, but do not treat it as a diagnosis or as complete medical history.";
    }

    $promptLines[] = "";
    $promptLines[] = "FULL HISTORY:";

    foreach ($allTests as $test) {
        $promptLines[] = "";
        $promptLines[] = "--- {$test['test_date']} | {$test['lab_name']} ---";
        $results = getTestResults($db, (int) $test['id']);
        $currentCat = null;
        foreach ($results as $r) {
            if ($r['category'] !== $currentCat) {
                $promptLines[] = "  [{$r['category']}]";
                $currentCat = $r['category'];
            }
            $flag = $r['flag'] ? " [{$r['flag']}]" : '';
            $ref = !empty($r['ref_range_text']) ? " (ref: {$r['ref_range_text']})" : '';
            $promptLines[] = "    {$r['test_name']}: {$r['value_text']} {$r['units']}{$flag}{$ref}";
        }
    }

    return [
        'system' => implode(' ', $systemLines),
        'prompt' => implode("\n", $promptLines),
    ];
}
