<?php

namespace Stanford\InlineTagInReport;

/** @var \Stanford\InlineTagInReport\InlineTagInReport $module */

try {
    $field = isset($_GET['field']) && is_string($_GET['field']) ? $_GET['field'] : '';
    $file_name = isset($_GET['file_name']) && is_string($_GET['file_name']) ? $_GET['file_name'] : '';
    $raw_report_id = isset($_GET['report_id']) && is_string($_GET['report_id']) ? $_GET['report_id'] : '';
    if (!ctype_digit($raw_report_id)) {
        throw new \RuntimeException('Invalid report ID.', 400);
    }
    $report_id = filter_var($raw_report_id, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
    if ($report_id === false) {
        throw new \RuntimeException('Invalid report ID.', 400);
    }

    $authContext = $module->authorizeMassDownload($report_id, $field);
    $module->setReportId($report_id);
    $module->massDownload($field, $file_name, $authContext);
} catch (\RuntimeException $e) {
    $code = (int)$e->getCode();
    if (!in_array($code, array(400, 403, 404), true)) {
        $code = 500;
    }
    $module->emError($e->getMessage());
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    $msg = $code === 500 ? 'Unable to generate download archive.' : $e->getMessage();
    echo json_encode(array('status' => 'error', 'message' => $msg));
} catch (\Exception $e) {
    $module->emError($e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(array('status' => 'error', 'message' => 'Unable to generate download archive.'));
}
