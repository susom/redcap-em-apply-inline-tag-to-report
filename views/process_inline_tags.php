<?php

namespace Stanford\InlineTagInReport;

/** @var \Stanford\InlineTagInReport\InlineTagInReport $this */
?>

<script src="<?php echo htmlspecialchars($this->getUrl('assets/js/inline_tags.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
<script type="text/javascript">
    Inline.fields = <?php echo json_encode($this->getFieldsWithInlineTag(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    Inline.primaryKey = <?php echo json_encode((string)\REDCap::getRecordIdField(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    Inline.reportId = <?php echo (int)$this->getReportId(); ?>;
    Inline.massDownloadURL = <?php echo json_encode($this->getUrl('ajax/mass_download.php', false, true), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
</script>
