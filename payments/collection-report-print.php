<?php
session_start();

require_once '../core/config.php';
require_once '../core/db.php';
require_once '../core/global_values.php';

// Collection Report (print / PDF)
// payments-collection.php-এর Report আইকন দুটো এখানে আসে।
// checkbox-এ selected row থাকলে (prs) শুধু সেগুলো, না থাকলে
// filter অনুযায়ী পুরো list — দৈনিক ও শ্রেণি/সেকশনভিত্তিক সারাংশসহ।

if (empty($sccode)) {
    die('Session expired. Please login again.');
}

$mode = $_GET['mode'] ?? 'print'; // print | pdf
if ($mode !== 'pdf') {
    $mode = 'print';
}

$session   = trim($_GET['session'] ?? '');
$cls       = trim($_GET['cls'] ?? '');
$sec       = trim($_GET['sec'] ?? '');
$collector = trim($_GET['collector'] ?? '');
$prs       = trim($_GET['prs'] ?? '');

// তারিখ যাচাই (Y-m-d), খালি/ভুল হলে আজকের তারিখ
function validDate($d)
{
    $dt = DateTime::createFromFormat('Y-m-d', (string) $d);
    return ($dt && $dt->format('Y-m-d') === $d) ? $d : null;
}
$today    = date('Y-m-d');
$dateFrom = validDate($_GET['dateFrom'] ?? '') ?? $today;
$dateTo   = validDate($_GET['dateTo'] ?? '') ?? $today;
if ($dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

// Selected PR নম্বর (থাকলে)
$prnos = [];
if ($prs !== '') {
    $prnos = array_values(array_filter(array_map('trim', explode(',', $prs)), function ($v) {
        return $v !== '';
    }));
}

$likeSy = '%' . $session . '%';

$sql = "
SELECT
    sp.stid,
    sp.prno,
    sp.prdate,
    sp.amount,
    sp.entryby,
    si.rollno,
    si.classname,
    si.sectionname,
    st.stnameeng,
    st.stnameben
FROM stpr sp
LEFT JOIN sessioninfo si
    ON si.stid = sp.stid
    AND si.sccode = sp.sccode
    AND si.sessionyear LIKE ?
LEFT JOIN students st
    ON st.stid = sp.stid
    AND st.sccode = sp.sccode
WHERE sp.sccode = ?
    AND sp.sessionyear LIKE ?
    AND sp.prdate BETWEEN ? AND ?
";
$params = [$likeSy, $sccode, $likeSy, $dateFrom, $dateTo];
$types  = 'sssss';

if ($cls !== '') {
    $sql .= " AND si.classname = ?";
    $params[] = $cls;
    $types .= 's';
}
if ($sec !== '') {
    $sql .= " AND si.sectionname = ?";
    $params[] = $sec;
    $types .= 's';
}
if ($collector !== '') {
    $sql .= " AND sp.entryby = ?";
    $params[] = $collector;
    $types .= 's';
}
if (!empty($prnos)) {
    $in = implode(',', array_fill(0, count($prnos), '?'));
    $sql .= " AND sp.prno IN ($in)";
    foreach ($prnos as $prno) {
        $params[] = $prno;
        $types .= 's';
    }
}

$sql .= "
ORDER BY sp.prdate ASC, si.classname ASC, si.sectionname ASC,
         CAST(si.rollno AS UNSIGNED) ASC, sp.prno ASC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();

$rows = [];
while ($row = $result->fetch_assoc()) {
    $rows[] = $row;
}

// ---------- সারাংশ হিসাব ----------
$daily = [];        // date => [count, students(set), total]
$classDaily = [];   // date => "class|section" => [class, section, count, total]
$detail = [];       // date => "class|section" => [class, section, rows[], subtotal]
$grandTotal = 0.0;

foreach ($rows as $row) {
    $date   = $row['prdate'];
    $class  = $row['classname'] ?? '';
    $sect   = $row['sectionname'] ?? '';
    $amount = (float) $row['amount'];
    $key    = $class . '|' . $sect;

    if (!isset($daily[$date])) {
        $daily[$date] = ['count' => 0, 'students' => [], 'total' => 0.0];
    }
    $daily[$date]['count']++;
    $daily[$date]['students'][$row['stid']] = true;
    $daily[$date]['total'] += $amount;

    if (!isset($classDaily[$date][$key])) {
        $classDaily[$date][$key] = ['class' => $class, 'section' => $sect, 'count' => 0, 'total' => 0.0];
    }
    $classDaily[$date][$key]['count']++;
    $classDaily[$date][$key]['total'] += $amount;

    if (!isset($detail[$date][$key])) {
        $detail[$date][$key] = ['class' => $class, 'section' => $sect, 'rows' => [], 'subtotal' => 0.0];
    }
    $detail[$date][$key]['rows'][] = $row;
    $detail[$date][$key]['subtotal'] += $amount;

    $grandTotal += $amount;
}

function e($v)
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
}
function taka($v)
{
    return number_format((float) $v, 2);
}

$scname    = !empty($scname) ? $scname : 'Institution Name';
$scaddress = $scaddress ?? '';
$scopeText = !empty($prnos)
    ? 'Selected receipts only (' . count($prnos) . ')'
    : 'All receipts (filtered list)';

ob_start();
?>
<!DOCTYPE html>
<html lang="bn">

<head>
    <meta charset="utf-8">
    <title>Collection Report</title>
    <style>
        body {
            font-family: 'solaimanlipi', 'dejavusans', sans-serif;
            font-size: 12px;
            color: #222;
            margin: 0;
        }

        .head {
            text-align: center;
            margin-bottom: 8px;
        }

        .head .name {
            font-size: 18px;
            font-weight: bold;
        }

        .head .addr {
            font-size: 12px;
        }

        .head .title {
            font-size: 15px;
            font-weight: bold;
            margin-top: 6px;
            text-decoration: underline;
        }

        .meta {
            font-size: 11px;
            margin: 6px 0 10px 0;
        }

        h3 {
            font-size: 13px;
            margin: 14px 0 5px 0;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
        }

        th,
        td {
            border: 1px solid #888;
            padding: 3px 6px;
        }

        th {
            background: #eee;
            text-align: center;
        }

        thead {
            display: table-header-group;
        }

        .num {
            text-align: right;
        }

        .center {
            text-align: center;
        }

        .subtotal td {
            font-weight: bold;
            background: #f5f5f5;
        }

        .grand td {
            font-weight: bold;
            background: #e2e2e2;
            font-size: 13px;
        }

        .group-head td {
            font-weight: bold;
            background: #f0f6f6;
        }

        @page {
            size: A4 portrait;
            margin: 10mm;
        }

        @media print {
            body {
                margin: 0;
            }
        }
    </style>
</head>

<body>
    <div class="head">
        <div class="name"><?= e($scname) ?></div>
        <?php if ($scaddress !== ''): ?>
            <div class="addr"><?= e($scaddress) ?></div>
        <?php endif; ?>
        <div class="title">Collection Report (আদায় রিপোর্ট)</div>
    </div>

    <div class="meta">
        <b>Date:</b> <?= e($dateFrom) ?> to <?= e($dateTo) ?>
        <?php if ($session !== ''): ?> | <b>Session:</b> <?= e($session) ?><?php endif; ?>
        <?php if ($cls !== ''): ?> | <b>Class:</b> <?= e($cls) ?><?php endif; ?>
        <?php if ($sec !== ''): ?> | <b>Section:</b> <?= e($sec) ?><?php endif; ?>
        <?php if ($collector !== ''): ?> | <b>Collected By:</b> <?= e($collector) ?><?php endif; ?>
        | <b>Scope:</b> <?= e($scopeText) ?>
        | <b>Generated:</b> <?= e(date('Y-m-d H:i')) ?>
    </div>

    <?php if (empty($rows)): ?>
        <table>
            <tr>
                <td class="center">কোনো আদায়ের তথ্য পাওয়া যায়নি (No collection data found for the selected filter).</td>
            </tr>
        </table>
    <?php else: ?>

        <h3>১. দৈনিক আদায় সারাংশ (Daily Summary)</h3>
        <table>
            <thead>
                <tr>
                    <th>Date (তারিখ)</th>
                    <th>Receipts</th>
                    <th>Students</th>
                    <th>Total Amount (টাকা)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($daily as $date => $d): ?>
                    <tr>
                        <td class="center"><?= e($date) ?></td>
                        <td class="center"><?= e($d['count']) ?></td>
                        <td class="center"><?= e(count($d['students'])) ?></td>
                        <td class="num"><?= e(taka($d['total'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="grand">
                    <td class="center">Grand Total</td>
                    <td class="center"><?= e(count($rows)) ?></td>
                    <td></td>
                    <td class="num"><?= e(taka($grandTotal)) ?></td>
                </tr>
            </tbody>
        </table>

        <h3>২. তারিখ অনুযায়ী শ্রেণি/সেকশনভিত্তিক আদায় (Date-wise Class/Section Summary)</h3>
        <table>
            <thead>
                <tr>
                    <th>Date (তারিখ)</th>
                    <th>Class (শ্রেণি)</th>
                    <th>Section (সেকশন)</th>
                    <th>Receipts</th>
                    <th>Total Amount (টাকা)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($classDaily as $date => $groups): ?>
                    <?php foreach ($groups as $g): ?>
                        <tr>
                            <td class="center"><?= e($date) ?></td>
                            <td><?= e($g['class']) ?></td>
                            <td><?= e($g['section']) ?></td>
                            <td class="center"><?= e($g['count']) ?></td>
                            <td class="num"><?= e(taka($g['total'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="subtotal">
                        <td colspan="3" class="num">Subtotal — <?= e($date) ?></td>
                        <td class="center"><?= e($daily[$date]['count']) ?></td>
                        <td class="num"><?= e(taka($daily[$date]['total'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="grand">
                    <td colspan="3" class="num">Grand Total</td>
                    <td class="center"><?= e(count($rows)) ?></td>
                    <td class="num"><?= e(taka($grandTotal)) ?></td>
                </tr>
            </tbody>
        </table>

        <h3>৩. বিস্তারিত তালিকা (Detail List)</h3>
        <table>
            <thead>
                <tr>
                    <th>Roll</th>
                    <th>Student Name</th>
                    <th>PR No</th>
                    <th>Collected By</th>
                    <th>Amount (টাকা)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($detail as $date => $groups): ?>
                    <?php foreach ($groups as $g): ?>
                        <tr class="group-head">
                            <td colspan="5">
                                <?= e($date) ?> — Class: <?= e($g['class']) ?><?= $g['section'] !== '' ? ' | Section: ' . e($g['section']) : '' ?>
                            </td>
                        </tr>
                        <?php foreach ($g['rows'] as $row): ?>
                            <tr>
                                <td class="center"><?= e($row['rollno']) ?></td>
                                <td>
                                    <?= e($row['stnameeng']) ?>
                                    <?php if (!empty($row['stnameben'])): ?>(<?= e($row['stnameben']) ?>)<?php endif; ?>
                                </td>
                                <td class="center"><?= e($row['prno']) ?></td>
                                <td><?= e($row['entryby']) ?></td>
                                <td class="num"><?= e(taka($row['amount'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="subtotal">
                            <td colspan="4" class="num">
                                Subtotal — <?= e($date) ?>, <?= e($g['class']) ?><?= $g['section'] !== '' ? ' (' . e($g['section']) . ')' : '' ?>
                                (<?= e(count($g['rows'])) ?> receipts)
                            </td>
                            <td class="num"><?= e(taka($g['subtotal'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="subtotal">
                        <td colspan="4" class="num">Day Total — <?= e($date) ?></td>
                        <td class="num"><?= e(taka($daily[$date]['total'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="grand">
                    <td colspan="4" class="num">Grand Total (<?= e(count($rows)) ?> receipts)</td>
                    <td class="num"><?= e(taka($grandTotal)) ?></td>
                </tr>
            </tbody>
        </table>

    <?php endif; ?>
</body>

</html>
<?php
$html = ob_get_clean();

if ($mode === 'print') {
    echo $html;
    echo "<script>window.onload=function(){window.print();};</script>";
    exit;
}

// mode = pdf (mPDF, selected-receipts.php-এর ধাঁচে)
require_once '../vendor/autoload.php';

ini_set('pcre.backtrack_limit', '5000000');

$defaultConfig = (new \Mpdf\Config\ConfigVariables())->getDefaults();
$fontDirs = $defaultConfig['fontDir'];

$defaultFontConfig = (new \Mpdf\Config\FontVariables())->getDefaults();
$fontData = $defaultFontConfig['fontdata'];

$fontFile = dirname(__DIR__) . '/fonts/solaimanlipi.ttf';
$hasBanglaFont = file_exists($fontFile);
if ($hasBanglaFont) {
    $fontDirs = array_merge($fontDirs, [dirname(__DIR__) . '/fonts']);
    $fontData = $fontData + [
        'solaimanlipi' => [
            'R' => 'solaimanlipi.ttf',
            'useOTL' => 0xFF,
            'useKashida' => 75,
        ],
    ];
}

$mpdf = new \Mpdf\Mpdf([
    'mode' => 'utf-8',
    'format' => 'A4',
    'margin_left' => 10,
    'margin_right' => 10,
    'margin_top' => 10,
    'margin_bottom' => 10,
    'fontDir' => $fontDirs,
    'fontdata' => $fontData,
    'default_font' => $hasBanglaFont ? 'solaimanlipi' : 'dejavusans',
]);

$mpdf->SetDisplayMode('fullpage');
$mpdf->WriteHTML($html);
$mpdf->Output('Collection_Report_' . $dateFrom . '_to_' . $dateTo . '.pdf', 'I');
exit;
