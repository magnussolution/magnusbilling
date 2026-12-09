<?php
/**
 * Source-level regression checks for CDR prefix summary bootstrap behavior.
 * Run: php protected/tests/regression/CdrPrefixSummaryTest.php
 */

$root = dirname(__DIR__, 3);
$command = file_get_contents($root . '/protected/commands/SummaryTablesCdrCommand.php');
$monthView = file_get_contents($root . '/classic/src/view/callSummaryMonthPrefix/List.js');
$callFailedView = file_get_contents($root . '/classic/src/view/callFailed/List.js');

function check($condition, $message)
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

check(strpos($command, 'private $affectedPrefixDays = [];') !== false,
    'prefix days must be tracked independently');
check(strpos($command, "const DAY_PREFIX_CHECKPOINT = 'pkg_cdr_summary_day_prefix_v2';") !== false,
    'existing partial prefix checkpoints must be invalidated once');
check(strpos($command, "collectPrefixSourceDays('pkg_cdr', 0, \$maxCdrId)") !== false,
    'first run must collect historical answered-call dates');
check(strpos($command, "collectPrefixSourceDays('pkg_cdr_failed', 0, \$maxFailedId)") !== false,
    'first run must collect historical failed-call dates');
check(strpos($command, 'upsertDayPrefix(0, $maxCdrId, 0, $maxFailedId);') !== false,
    'first run must aggregate all historical prefix CDRs without a date restriction');
check(strpos($command, 'foreach ($this->affectedPrefixMonths() as $month => $range)') !== false,
    'monthly prefix rebuilds must use prefix-specific affected dates');
check(substr_count($command,
    'COALESCE(SUM(sessiontime) / NULLIF(SUM(nbcall), 0), 0)') >= 7,
    'failed-only periods must use a zero ALOC in every summary rollup');
check(strpos($monthView, "dateRenderer('m/Y')") !== false,
    'monthly prefix reports must display MM/YYYY');

foreach (['Day', 'Month', 'Per'] as $period) {
    $viewDirectory = $root . '/classic/src/view/callSummary' . $period . 'Prefix/';
    $listView = file_get_contents($viewDirectory . 'List.js');
    $formView = file_get_contents($viewDirectory . 'Form.js');
    check(strpos($listView, 'Math.floor(Number(value) || 0)') !== false,
        $period . ' prefix duration must discard fractional minutes');
    check(strpos($formView, 'Math.floor(Number(value) || 0)') !== false,
        $period . ' prefix total duration must discard fractional minutes');
}

check((bool) preg_match("/header: t\\('CallerID'\\).*?hidden: false/s", $callFailedView),
    'CallerID must be visible by default in failed CDRs');

echo "PASS: prefix bootstrap, ALOC, date/duration formatting, and CallerID defaults.\n";
