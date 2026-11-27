<?php
/**
 * HealthVault – AI Reports History API
 *
 * GET  api/reports.php          – List all saved AI analyses for the authenticated user.
 * GET  api/reports.php?id=N     – Retrieve the full text of a single saved analysis.
 * DELETE api/reports.php?id=N  – Delete a saved analysis.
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

$db     = getDb();
$userId = (int) $authUser['id'];
$method = $_SERVER['REQUEST_METHOD'];
$id     = isset($_GET['id']) ? (int) $_GET['id'] : null;

/* ── DELETE ──────────────────────────────────────────────────────── */
if ($method === 'DELETE') {
    requireApiCsrf();
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Report ID is required.']);
        exit;
    }

    $deleted = deleteAnalysis($db, $id, $userId);

    if (!$deleted) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Report not found.']);
        exit;
    }

    echo json_encode(['success' => true]);
    exit;
}

/* ── GET single ─────────────────────────────────────────────────── */
if ($method === 'GET' && $id) {
    $report = getAnalysisById($db, $id, $userId);

    if (!$report) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Report not found.']);
        exit;
    }

    echo json_encode([
        'success'  => true,
        'report'   => [
            'id'            => (int) $report['id'],
            'blood_test_id' => $report['blood_test_id'] ? (int) $report['blood_test_id'] : null,
            'analysis_type' => $report['analysis_type'],
            'tokens_used'   => (int) $report['tokens_used'],
            'model_name'    => $report['model_name'],
            'cost_usd'      => $report['cost_usd'] !== null ? (float) $report['cost_usd'] : null,
            'created_at'    => $report['created_at'],
            'test_date'     => $report['test_date'],
            'lab_name'      => $report['lab_name'],
            'analysis'      => $report['response_text'],
        ],
    ]);
    exit;
}

/* ── GET list ───────────────────────────────────────────────────── */
if ($method === 'GET') {
    $rows = getAnalysisHistory($db, $userId);

    $reports = array_map(static function (array $r): array {
        return [
            'id'            => (int) $r['id'],
            'blood_test_id' => $r['blood_test_id'] ? (int) $r['blood_test_id'] : null,
            'analysis_type' => $r['analysis_type'],
            'tokens_used'   => (int) $r['tokens_used'],
            'model_name'    => $r['model_name'],
            'cost_usd'      => $r['cost_usd'] !== null ? (float) $r['cost_usd'] : null,
            'created_at'    => $r['created_at'],
            'test_date'     => $r['test_date'],
            'lab_name'      => $r['lab_name'],
        ];
    }, $rows);

    echo json_encode(['success' => true, 'reports' => $reports]);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
