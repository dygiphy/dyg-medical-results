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
    $allTests   = getBloodTestList($db, $userId);
    $promptData = buildReportPrompt($allTests, $db, $medicalContext);

    $systemPrompt = buildAnalysisSystemPrompt($thinkingLevel);

    if ($exportPrompt) {
        echo json_encode([
            'success'        => true,
            'analysis_type'  => $type,
            'model'          => $selectedModel,
            'thinking_level' => $thinkingLevel,
            'system_prompt'  => $systemPrompt,
            'prompt'         => $promptData,
        ]);
        exit;
    }

    if (!checkAiRateLimit($db, $userId)) {
        http_response_code(429);
        echo json_encode(['success' => false, 'error' => 'Rate limit reached. Please wait before requesting another analysis.']);
        exit;
    }

    $hash = hash('sha256', implode("\n", [$selectedModel, $thinkingLevel, $promptData]));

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
        'prompt'      => $promptData,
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
 * Build the system prompt for a full-history report.
 *
 * @param string $thinkingLevel Requested report depth.
 * @return string System prompt text.
 */
function buildAnalysisSystemPrompt(string $thinkingLevel): string
{
    $basePrompt = "You are an experienced GP and pathologist explaining blood test results to the patient in plain English. "
        . "Write in a calm, practical, patient-friendly style in a voice directly to the patient for someone who wants to understand what matters, what might be connected, and what to ask their doctor next. "
        . "Use clear markdown-style headings (##). "
        . "Avoid medical jargon where possible. If a medical term is useful, explain it briefly in everyday language. "
        . "Provide the patient with likely explanations for exceptional results, while looking for overall diagnostic patterns across results and over time. "
        . "Do not pad the report with generic health advice or marker-by-marker commentary when it does not help the patient understand what matters. ";


    return $basePrompt . getThinkingInstruction($thinkingLevel);
}

/**
 * Return model-agnostic thinking guidance for the report prompt.
 *
 * @param string $thinkingLevel
 * @return string
 */
function getThinkingInstruction(string $thinkingLevel): string
{
    if ($thinkingLevel === 'fast') {
        return 'Use a concise reasoning pass. Prioritise the results most likely to matter to the patient, major changes over time, simple connections between related results, and practical next steps. Aim for 350-500 words for full-history reports.';
    }

    if ($thinkingLevel === 'deep') {
        return 'Use a deep reasoning pass. Compare results across time, explain how related results may fit together, separate likely important changes from minor variation, and give focused doctor-discussion points. Aim for 750-1000 words for full-history reports.';
    }

    return 'Use a balanced reasoning pass. Cover important trends, abnormal values, positive results, and simple connections between related results with enough context for an informed patient. Aim for 500-750 words for full-history reports.';
}

/**
 * Add optional medical history and health context to an AI prompt.
 *
 * @param array  $lines
 * @param string $medicalContext
 * @return void
 */
function appendMedicalContext(array &$lines, string $medicalContext): void
{
    if ($medicalContext === '') {
        return;
    }

    $lines[] = "";
    $lines[] = "MEDICAL HISTORY AND HEALTH CONTEXT PROVIDED BY THE PATIENT:";
    $lines[] = $medicalContext;
    $lines[] = "";
    $lines[] = "Use this context to interpret patterns and suggest discussion points, but do not treat it as a diagnosis or as complete medical history.";
}

/**
 * Build the full-history report prompt.
 *
 * @param array  $allTests
 * @param PDO    $db
 * @param string $medicalContext
 * @return string
 */
function buildReportPrompt(array $allTests, PDO $db, string $medicalContext = ''): string
{
    $lines = [
        "Please analyse the following blood test history.",
        "",
        "Number of tests: " . count($allTests),
    ];

    appendMedicalContext($lines, $medicalContext);

    $lines[] = "";
    $lines[] = "FULL HISTORY:";

    foreach ($allTests as $test) {
        $lines[] = "";
        $lines[] = "─── {$test['test_date']} | {$test['lab_name']} ───────────────";
        $results = getTestResults($db, (int) $test['id']);
        $currentCat = null;
        foreach ($results as $r) {
            if ($r['category'] !== $currentCat) {
                $lines[] = "  [{$r['category']}]";
                $currentCat = $r['category'];
            }
            $flag = $r['flag'] ? " [{$r['flag']}]" : '';
            $ref = !empty($r['ref_range_text']) ? " (ref: {$r['ref_range_text']})" : '';
            $lines[] = "    {$r['test_name']}: {$r['value_text']} {$r['units']}{$flag}{$ref}";
        }
    }

    $lines[] = "";
    $lines[] = "Please structure your response with the following sections:";
    $lines[] = "## At a Glance";
    $lines[] = "Give 3-5 short bullets covering the results most likely to matter to the patient.";
    $lines[] = "## Results to Follow Up";
    $lines[] = "Cover only positive/reactive/detected results, out-of-range results, ongoing abnormalities, worsening trends, or important changes. For each item, explain what was seen, common reasons it can happen, and one practical next step to discuss with the doctor.";
    $lines[] = "## How the Results Fit Together";
    $lines[] = "Explain any useful links between related results and the patient's medical history/context in plain English. Only include links supported by the data, and clearly say when something is only a possibility.";
    $lines[] = "## Reassuring Signs";
    $lines[] = "Briefly mention normal, stable, or improving areas that meaningfully reduce concern. Use 2-4 bullets.";
    $lines[] = "## Questions for Your Doctor";
    $lines[] = "Give a short prioritised checklist of follow-up questions, repeat tests, or checks to ask about. Avoid broad lifestyle advice unless it directly follows from the results.";
    $lines[] = "## Important Note";

    return implode("\n", $lines);
}
