<?php

namespace Stanford\InlineTagInReport;
require_once "emLoggerTrait.php";

use ZipArchive;

/**
 * Class InlineTagInReport
 * @package Stanford\InlineTagInReport
 * @property \Project $project;
 * @property int $reportId;
 * @property array $report
 * @property array $fieldsWithInlineTag
 * @property ZipArchive $zipFolder
 */
class InlineTagInReport extends \ExternalModules\AbstractExternalModule
{

    use emLoggerTrait;

    private $project;

    private $reportId;

    private $report;

    private $fieldsWithInlineTag;

    private $zipFolder;

    public function __construct()
    {
        global $Proj;
        parent::__construct();
        $this->setProject($Proj);
    }

    public function redcap_every_page_top(int $project_id)
    {
        if (strpos($_SERVER['SCRIPT_NAME'], 'DataExport/index') !== false && isset($_GET['report_id'])) {
            $reportId = filter_var($_GET['report_id'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
            if ($reportId === false) {
                return;
            }
            $this->setReportId($reportId);
            $this->setFieldsWithInlineTag();

            // if we have fields with @INLINE tags then call function to process them
            if ($this->getFieldsWithInlineTag()) {
                $this->includeFile(rtrim(APP_PATH_WEBROOT_FULL, '/') . APP_PATH_WEBROOT . 'Resources/js/DataEntrySurveyCommon.js');
                $this->includeFile("views/process_inline_tags.php");
            }
        }
    }

    /**
     * Authorize the current user to mass-download an @INLINE file field from a report.
     * Enforces REDCap auth, project membership, report access restrictions, export/form rights, and DAG scoping.
     *
     * @param int $reportId
     * @param string $fieldName
     * @return array
     * @throws \RuntimeException
     */
    public function authorizeMassDownload(int $reportId, string $fieldName): array
    {
        if (!defined('USERID') || !is_string(USERID) || trim(USERID) === '' || USERID === '[survey respondent]') {
            throw new \RuntimeException('Authentication required.', 403);
        }
        $userId = trim(USERID);

        $projectId = (int)$this->getProjectId();
        $reqPid = isset($_GET['pid'])
            ? filter_var($_GET['pid'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)))
            : $projectId;
        if ($projectId <= 0 || $reqPid === false || $reqPid !== $projectId) {
            throw new \RuntimeException('Invalid project context.', 403);
        }

        if (!$this->getProject()) {
            $this->setProject(new \Project($projectId));
        }
        $project = $this->getProject();

        if ($reportId <= 0) {
            throw new \RuntimeException('Invalid report ID.', 400);
        }
        if ($fieldName === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $fieldName) || !isset($project->metadata[$fieldName])) {
            throw new \RuntimeException('Invalid field name.', 400);
        }

        $fieldMeta = $project->metadata[$fieldName];
        if (($fieldMeta['element_type'] ?? '') !== 'file'
            || strpos((string)($fieldMeta['misc'] ?? ''), '@INLINE') === false) {
            throw new \RuntimeException('Requested field is not an @INLINE file upload field.', 403);
        }

        $isSuperUser = defined('SUPER_USER') && (string)SUPER_USER === '1';
        $allRights = \REDCap::getUserRights($userId);
        $userRights = (is_array($allRights) && isset($allRights[$userId]) && is_array($allRights[$userId]))
            ? $allRights[$userId]
            : null;
        if (!$isSuperUser && $userRights === null) {
            throw new \RuntimeException('You do not have access to this project.', 403);
        }

        // Verify report belongs to this project and the user is permitted to view it.
        $rq = $this->query(
            'SELECT report_id, project_id, user_access FROM redcap_reports WHERE report_id = ? AND project_id = ?',
            array($reportId, $projectId)
        );
        $reportRow = $rq ? $rq->fetch_assoc() : null;
        if (!$reportRow) {
            throw new \RuntimeException('Report not found.', 404);
        }

        if (!$isSuperUser && ($reportRow['user_access'] ?? '') !== 'ALL') {
            $hasReportAccess = false;
            $uq = $this->query(
                'SELECT 1 FROM redcap_reports_access_users WHERE report_id = ? AND username = ? LIMIT 1',
                array($reportId, $userId)
            );
            if ($uq && $uq->num_rows > 0) {
                $hasReportAccess = true;
            }
            if (!$hasReportAccess && !empty($userRights['role_id'])) {
                $roleQ = $this->query(
                    'SELECT 1 FROM redcap_reports_access_roles WHERE report_id = ? AND role_id = ? LIMIT 1',
                    array($reportId, (int)$userRights['role_id'])
                );
                if ($roleQ && $roleQ->num_rows > 0) {
                    $hasReportAccess = true;
                }
            }
            if (!$hasReportAccess && !empty($userRights['group_id'])) {
                $dagQ = $this->query(
                    'SELECT 1 FROM redcap_reports_access_dags WHERE report_id = ? AND group_id = ? LIMIT 1',
                    array($reportId, (int)$userRights['group_id'])
                );
                if ($dagQ && $dagQ->num_rows > 0) {
                    $hasReportAccess = true;
                }
            }
            if (!$hasReportAccess) {
                throw new \RuntimeException('You do not have access to this report.', 403);
            }
        }

        // Verify the requested field is actually included in the report.
        $fq = $this->query(
            'SELECT 1 FROM redcap_reports_fields WHERE report_id = ? AND field_name = ? LIMIT 1',
            array($reportId, $fieldName)
        );
        if (!$fq || $fq->num_rows === 0) {
            throw new \RuntimeException('Requested field is not part of this report.', 403);
        }

        if (!$isSuperUser && !$this->canExportField($fieldName, $userRights, false)) {
            throw new \RuntimeException('Full data export rights and instrument access are required to download these files.', 403);
        }

        $groupId = (!$isSuperUser && !empty($userRights['group_id'])) ? (int)$userRights['group_id'] : null;

        return array(
            'project_id' => $projectId,
            'user_id' => $userId,
            'is_super_user' => $isSuperUser,
            'user_rights' => $userRights ?? array(),
            'group_id' => $groupId,
        );
    }

    private function canExportField(string $fieldName, array $userRights, bool $isSuperUser): bool
    {
        if ($isSuperUser) {
            return true;
        }
        $project = $this->getProject();
        if (!$project || !isset($project->metadata[$fieldName])) {
            return false;
        }
        $formName = (string)($project->metadata[$fieldName]['form_name'] ?? '');
        if ($formName === '') {
            return false;
        }
        if (!self::canViewForm($userRights, $formName)) {
            return false;
        }
        $hasFormsExport = isset($userRights['forms_export']) && is_array($userRights['forms_export']);
        $exportRight = $hasFormsExport
            ? (int)($userRights['forms_export'][$formName] ?? 0)
            : (int)($userRights['data_export_tool'] ?? 0);
        // Raw uploaded files and filename labels require Full Data Set export rights (1).
        return $exportRight === 1;
    }

    /** Any access to a form. REDCap stores 128 for "no access" and higher values for access since the per-form delete right exists; 0 to 3 are the old values. */
    private static function canViewForm(array $rights, $form)
    {
        $right = $rights['forms'][$form] ?? '';
        return method_exists('\UserRights', 'hasDataViewingRights')
            ? !\UserRights::hasDataViewingRights($right, 'no-access')
            : in_array((string) $right, ['1', '2', '3'], true);
    }

    /**
     * Sanitize an archive entry filename to prevent Zip Slip and control-character issues.
     */
    public function sanitizeZipEntryName(string $name): string
    {
        $name = str_replace("\0", '', $name);
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', $name);
        $name = str_replace('..', '', $name);
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
        $name = ltrim($name, '. _-');
        if ($name === '' || $name === '.' || $name === '..') {
            return 'file';
        }
        if (strlen($name) > 200) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $base = substr(pathinfo($name, PATHINFO_FILENAME), 0, $ext !== '' ? 199 - strlen($ext) : 200);
            $name = $ext !== '' ? $base . '.' . $ext : $base;
        }
        return $name;
    }

    /**
     * @throws \Exception
     */
    public function massDownload($fieldName, $outputFileFormat, ?array $authContext = null)
    {
        $fieldName = (string)$fieldName;
        $outputFileFormat = (string)$outputFileFormat;
        if ($authContext === null) {
            $authContext = $this->authorizeMassDownload((int)$this->getReportId(), $fieldName);
        }

        $projectId = (int)$authContext['project_id'];
        $isSuperUser = (bool)$authContext['is_super_user'];
        $userRights = (array)$authContext['user_rights'];
        $groupId = $authContext['group_id'];

        $safeTempBase = date("YmdHis") . '_' . preg_replace('/[^a-z0-9_]/', '', $fieldName) . '_' . bin2hex(random_bytes(8)) . '.zip';
        $fileName = $this->getSafePath($safeTempBase, APP_PATH_TEMP);

        $zip = new ZipArchive();
        $this->setZipFolder($zip);
        $zipOpened = false;
        $cleanedUp = false;
        $prevIgnoreAbort = ignore_user_abort(true);

        $cleanup = function () use (&$zip, &$zipOpened, &$fileName, &$cleanedUp) {
            if ($cleanedUp) {
                return;
            }
            $cleanedUp = true;
            if ($zipOpened && $zip instanceof ZipArchive) {
                $zip->close();
                $zipOpened = false;
            }
            if (is_string($fileName) && $fileName !== '' && is_file($fileName)) {
                @unlink($fileName);
            }
        };
        register_shutdown_function($cleanup);

        try {
            if ($zip->open($fileName, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new \RuntimeException('Unable to create zip archive.', 500);
            }
            $zipOpened = true;

            // Collect only authorized fields referenced in outputFileFormat plus record ID and target file field.
            $recordIdField = \REDCap::getRecordIdField();
            $fieldsToFetch = array($recordIdField, $fieldName);
            $allowedLabelFields = array();
            if ($outputFileFormat !== '' && preg_match_all('/\[([a-z0-9_]+)\]/i', $outputFileFormat, $matches)) {
                foreach ($matches[1] as $candidate) {
                    if ($this->canExportField($candidate, $userRights, $isSuperUser)) {
                        $fieldsToFetch[] = $candidate;
                        $allowedLabelFields[$candidate] = true;
                    }
                }
            }
            $fieldsToFetch = array_values(array_unique($fieldsToFetch));

            // Fetch record data strictly scoped to project and user's DAG.
            $getDataParams = array(
                'project_id' => $projectId,
                'return_format' => 'array',
                'fields' => $fieldsToFetch,
            );
            if ($groupId !== null) {
                $getDataParams['groups'] = array($groupId);
            }
            $records = \REDCap::getData($getDataParams);

            $report = $this->getReport();
            if (!is_array($report)) {
                throw new \RuntimeException('Report data unavailable.', 404);
            }

            $usedNames = array();
            $nextSuffix = array(); // next number to try per name, so many files with one name stay fast
            foreach ($report as $id => $events) {
                if (!is_array($events) || !isset($records[$id]) || !is_array($records[$id])) {
                    continue;
                }
                foreach ($events as $eventId => $fieldsArray) {
                    if (!is_array($fieldsArray) || !isset($records[$id][$eventId]) || !is_array($records[$id][$eventId])) {
                        continue;
                    }
                    foreach ($fieldsArray as $fieldId => $field) {
                        if ($fieldId !== $fieldName) {
                            continue;
                        }
                        $edocId = $records[$id][$eventId][$fieldName] ?? '';
                        if ($edocId === '' || !ctype_digit((string)$edocId)) {
                            continue;
                        }
                        $edocIdInt = (int)$edocId;
                        // Verify edoc belongs to the active project before reading.
                        $eq = $this->query(
                            'SELECT 1 FROM redcap_edocs_metadata WHERE doc_id = ? AND project_id = ? AND delete_date IS NULL LIMIT 1',
                            array($edocIdInt, $projectId)
                        );
                        if (!$eq || $eq->num_rows === 0) {
                            continue;
                        }

                        $content = \Files::getEdocContentsAttributes($edocIdInt);
                        if (!is_array($content) || !isset($content[2])) {
                            continue;
                        }

                        $prefix = $this->replaceRecordLabels($outputFileFormat, $records[$id][$eventId], $allowedLabelFields);
                        $entryBase = $this->sanitizeZipEntryName(($prefix !== false ? $prefix : '') . (string)$field);
                        $entryName = $entryBase;
                        $suffix = $nextSuffix[$entryBase] ?? 1;
                        while (isset($usedNames[$entryName])) {
                            $ext = pathinfo($entryBase, PATHINFO_EXTENSION);
                            $stem = pathinfo($entryBase, PATHINFO_FILENAME);
                            $entryName = $ext !== '' ? ($stem . '_' . $suffix . '.' . $ext) : ($stem . '_' . $suffix);
                            $suffix++;
                        }
                        $usedNames[$entryName] = true;
                        $nextSuffix[$entryBase] = $suffix;
                        $zip->addFromString('files/' . $entryName, $content[2]);
                    }
                }
            }

            $zip->close();
            $zipOpened = false;

            if (!is_file($fileName)) {
                throw new \RuntimeException('No files available to download.', 404);
            }
            $this->downloadZipFile($fileName, 'files.zip');
        } finally {
            $cleanup();
            ignore_user_abort($prevIgnoreAbort);
        }
    }

    public function replaceRecordLabels($text, $row, ?array $allowedFields = null)
    {
        $text = (string)$text;
        $origin = $text;
        preg_match_all("/\[(.*?)\]/", $text, $matches);
        foreach ($matches[1] as $match) {
            if ($allowedFields !== null && !isset($allowedFields[$match])) {
                continue;
            }
            if (isset($row[$match]) && is_scalar($row[$match])) {
                $text = str_replace('[' . $match . ']', (string)$row[$match], $text);
            }
        }
        if ($origin !== $text) {
            $text = str_replace(array('[', ']'), '', $text);
            return $text;
        }
        return false;
    }

    private function downloadZipFile($path, $fileName)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . $this->addFileNameToContentDisposition($fileName) . '"');
        header('Content-Type: application/zip');
        header('Content-Length: ' . filesize($path));
        readfile($path);
    }

    function addFileNameToContentDisposition(string $fileName): string
    {
        return $this->sanitizeZipEntryName(str_replace(array("\r", "\n", '"'), '', $fileName));
    }

    /**
     * @param string $path
     */
    public function includeFile($path)
    {
        include_once $path;
    }

    /**
     * @return \Project
     */
    public function getProject()
    {
        return $this->project;
    }

    /**
     * @param \Project $project
     */
    public function setProject($project)
    {
        $this->project = $project;
    }

    /**
     * @return int
     */
    public function getReportId()
    {
        return $this->reportId;
    }

    /**
     * @param int $reportId
     */
    public function setReportId($reportId)
    {
        $this->setReport(\REDCap::getReport((int)$reportId, 'array'));
        $this->reportId = (int)$reportId;
    }

    /**
     * @return array
     */
    public function getReport()
    {
        return $this->report;
    }

    /**
     * @param array $report
     */
    public function setReport($report)
    {
        $this->report = $report;
    }

    /**
     * @return array
     */
    public function getFieldsWithInlineTag()
    {
        return $this->fieldsWithInlineTag;
    }

    /**
     * @param array $fieldsWithInlineTag
     */
    public function setFieldsWithInlineTag()
    {
        $array = [];
        $report = $this->getReport();
        if (!is_array($report)) {
            return;
        }
        $project = $this->getProject();
        foreach ($report as $id => $events) {
            if (!is_array($events)) {
                continue;
            }
            foreach ($events as $eventId => $fieldsArray) {
                if (!is_array($fieldsArray)) {
                    continue;
                }
                foreach ($fieldsArray as $fieldId => $field) {
                    if ($project && isset($project->metadata[$fieldId])
                        && strpos((string)($project->metadata[$fieldId]['misc'] ?? ''), '@INLINE') !== false) {
                        $array[] = $fieldId;
                    }
                }
            }
        }
        if (!empty($array)) {
            $this->fieldsWithInlineTag = array_values(array_unique($array));
        }
    }

    /**
     * @return ZipArchive
     */
    public function getZipFolder()
    {
        return $this->zipFolder;
    }

    /**
     * @param ZipArchive $zipFolder
     */
    public function setZipFolder($zipFolder)
    {
        $this->zipFolder = $zipFolder;
    }
}
