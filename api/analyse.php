<?php
/**
 * HealthVault – AI Analysis API
 *
 * POST api/analyse.php
 *
 * Body (JSON):
 *   { "blood_test_id": 6 }          – Analyse a specific test date
 *   { "blood_test_id": null }        – Analyse full history
 *   { "force_refresh": true }        – Bypass cache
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

if (!checkAiRateLimit($db, $userId)) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => 'Rate limit reached. Please wait before requesting another analysis.']);
    exit;
}

$body         = json_decode(file_get_contents('php://input'), true);
$bloodTestId  = isset($body['blood_test_id']) ? (int) $body['blood_test_id'] : null;
$forceRefresh = !empty($body['force_refresh']);
$medicalContext = sanitizeMedicalContext($body['medical_context'] ?? '');
$selectedModel = sanitizeAnalysisModel($body['model'] ?? AI_MODEL);
$thinkingLevel = sanitizeThinkingLevel($body['thinking_level'] ?? 'standard');
$type         = $bloodTestId ? 'single' : 'history';

try {
    set_time_limit(360);

    // ─── Build prompt ────────────────────────────────────────────────
    $patientAge = 'unknown';
    $patientSex = 'Male';

    if ($bloodTestId) {
        $test = getBloodTest($db, $bloodTestId, $userId);
        if (!$test) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Test not found.']);
            exit;
        }
        $promptData = buildSingleTestPrompt($test, $patientSex, $patientAge, $db, $userId, $medicalContext);
    } else {
        $allTests   = getBloodTestList($db, $userId);
        $promptData = buildHistoryPrompt($allTests, $db, $userId, $patientSex, $patientAge, $medicalContext);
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

    $systemPrompt = "You are an experienced GP and pathologist providing plain-English interpretation of blood test results for an informed patient. "
        . "Your response must be thorough, detailed, and accessible, written for an intelligent non-medical reader. "
        . "Structure your response with clear sections using markdown-style headings (##). "
        . "For every result that is outside the reference range or flagged as high or low, you MUST provide: "
        . "(1) a plain-English explanation of what the result means and why it matters; "
        . "(2) the most common causes or contributing factors; "
        . "(3) practical lifestyle, dietary, or medical steps the patient could discuss with their doctor to improve or monitor it. "
        . "Do NOT give specific diagnoses or prescribe treatments – frame improvement suggestions as things to raise with their doctor. "
        . "Be balanced: acknowledge normal results positively, and explain abnormal results calmly with context. "
        . "Always include a section at the end titled '## Important Note' reminding the reader this is an AI interpretation and not a substitute for medical advice.";
    $systemPrompt .= ' ' . getThinkingInstruction($thinkingLevel);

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
    saveAnalysis($db, $userId, $bloodTestId, $type, $hash, $analysisText, $tokens, $modelUsed, $costUsd);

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
 * Return model-agnostic thinking guidance for the report prompt.
 *
 * @param string $thinkingLevel
 * @return string
 */
function getThinkingInstruction(string $thinkingLevel): string
{
    if ($thinkingLevel === 'fast') {
        return 'Use a concise reasoning pass: prioritise the most clinically relevant abnormalities, major trends, and practical next steps without exhaustive marker-by-marker commentary.';
    }

    if ($thinkingLevel === 'deep') {
        return 'Use a deep reasoning pass: compare results across time, explain subtle pattern changes, distinguish likely significance from noise, and provide more detailed doctor-discussion points.';
    }

    return 'Use a balanced reasoning pass: cover important trends and abnormal values with enough context for an informed patient.';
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
 * Build a prompt for a single blood test date analysis.
 * Includes historical trend context for each test code present in this session,
 * so the AI can identify improving or worsening patterns.
 *
 * @param array  $test       Full test record with results.
 * @param string $sex
 * @param string $age
 * @param PDO    $db
 * @param int    $userId
 * @param string $medicalContext
 * @return string
 */
function buildSingleTestPrompt(array $test, string $sex, string $age, PDO $db, int $userId, string $medicalContext = ''): string
{
    $lines = [
        "Please analyse the following blood test results and provide a thorough plain-English interpretation.",
        "Where historical data is provided below, identify trends (improving, stable, or worsening) for each marker.",
        "",
        "Patient: {$sex}, age {$age}",
        "Test date: {$test['test_date']}",
        "Laboratory: {$test['lab_name']}",
    ];

    appendMedicalContext($lines, $medicalContext);

    $lines[] = "";
    $lines[] = "CURRENT RESULTS:";
    $lines[] = "─────────────────────────────────────";

    $currentCat = null;
    $testCodes  = [];
    foreach ($test['results'] as $r) {
        $testCodes[] = $r['test_code'];
        if ($r['category'] !== $currentCat) {
            $lines[] = "";
            $lines[] = "[ {$r['category']} ]";
            $currentCat = $r['category'];
        }
        $flag  = $r['flag'] ? " *** {$r['flag']} ***" : '';
        $ref   = $r['ref_range_text'] ?? '';
        $lines[] = "  {$r['test_name']}: {$r['value_text']} {$r['units']}{$flag}  (ref: {$ref})";
    }

    // ── Historical trend context ──────────────────────────────────
    $history = getHistoricalValuesForCodes($db, $userId, $testCodes, (int) $test['id']);

    if (!empty($history)) {
        // Group by test code for a compact presentation
        $byCode = [];
        foreach ($history as $row) {
            $byCode[$row['test_code']][] = $row;
        }

        $lines[] = "";
        $lines[] = "HISTORICAL READINGS FOR THESE TESTS (oldest → newest, for trend analysis):";
        $lines[] = "─────────────────────────────────────────────────────────────────────────";

        foreach ($byCode as $code => $rows) {
            $name    = $rows[0]['test_name'] ?? $code;
            $entries = array_map(static function (array $r): string {
                $flag = $r['flag'] ? " [{$r['flag']}]" : '';
                return "{$r['test_date']}: {$r['value_text']} {$r['units']}{$flag}";
            }, $rows);
            $lines[] = "  {$name}: " . implode(' | ', $entries);
        }
    }

    $lines[] = "";
    $lines[] = "Please structure your response with the following sections:";
    $lines[] = "## Overall Assessment";
    $lines[] = "## Key Findings (both normal and abnormal)";
    $lines[] = "## Trends Over Time";
    $lines[] = "For this section, comment on the direction of travel for EACH marker that has prior readings – is it improving, stable, or worsening?";
    $lines[] = "## Items Requiring Attention";
    $lines[] = "For this section, address EACH out-of-range result individually with three sub-points: what it means, likely causes, and what the patient could do to improve it (diet, lifestyle, or medical follow-up to discuss with their doctor).";
    $lines[] = "## Possible Causes and Context";
    $lines[] = "## Suggested Next Steps";
    $lines[] = "## Important Note";

    return implode("\n", $lines);
}

/**
 * Build a prompt for full history analysis.
 *
 * @param array  $allTests
 * @param PDO    $db
 * @param int    $userId
 * @param string $sex
 * @param string $age
 * @param string $medicalContext
 * @return string
 */
function buildHistoryPrompt(array $allTests, PDO $db, int $userId, string $sex, string $age, string $medicalContext = ''): string
{
    $lines = [
        "Please analyse the following blood test history and identify trends, improvements, deteriorations, and overall patterns over time.",
        "",
        "Patient: {$sex}, age {$age}",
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
            $lines[] = "    {$r['test_name']}: {$r['value_text']} {$r['units']}{$flag}";
        }
    }

    $lines[] = "";
    $lines[] = "Please structure your response with the following sections:";
    $lines[] = "## Overall Health Trajectory";
    $lines[] = "## Notable Trends (what is improving, staying stable, or worsening)";
    $lines[] = "## Key Findings That Warrant Attention";
    $lines[] = "For this section, address EACH persistently abnormal or worsening result individually with three sub-points: what the trend means, likely contributing factors, and practical steps the patient could discuss with their doctor to address it.";
    $lines[] = "## Areas of Concern";
    $lines[] = "## Positive Indicators";
    $lines[] = "## Recommended Discussions with Your Doctor";
    $lines[] = "## Important Note";

    return implode("\n", $lines);
}
