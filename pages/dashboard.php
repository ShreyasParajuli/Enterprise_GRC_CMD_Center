<?php
require_once __DIR__ . '/../config/init.php';
requireLogin();
require_once __DIR__ . '/../modules/risks/helpers/risk_helper.php';

$pageTitle = 'GRC Command Center';
$levels = ['Critical', 'High', 'Medium', 'Low'];
$riskColors = ['Critical' => '#EF4444', 'High' => '#F97316', 'Medium' => '#EAB308', 'Low' => '#64748B'];
$treatmentOptions = ['Mitigate', 'Accept', 'Transfer', 'Avoid'];
$severity = in_array($_GET['severity'] ?? '', $levels, true) ? $_GET['severity'] : '';
$framework = trim($_GET['framework'] ?? '');
$departmentId = filter_var($_GET['department_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : '';
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : '';

$departments = $pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll();
$frameworks = [];
$auditAvailable = true;
try {
    $frameworks = $pdo->query("SELECT DISTINCT framework FROM audits WHERE framework IS NOT NULL AND framework <> '' ORDER BY framework")->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    $auditAvailable = false;
}
if ($framework !== '' && !in_array($framework, $frameworks, true)) $framework = '';

function dashboardRiskUrl(array $params = []): string
{
    return BASE_URL . '/modules/risks/index.php?' . http_build_query($params);
}

function heatmapColor(int $score, bool $active): string
{
    $color = $score >= 16 ? '239,68,68' : ($score >= 11 ? '249,115,22' : ($score >= 6 ? '234,179,8' : '100,116,139'));
    return 'rgba(' . $color . ',' . ($active ? '1' : '.15') . ')';
}

$riskWhere = ["r.status NOT IN ('Closed', 'Archived')"];
$riskParams = [];
if ($departmentId) { $riskWhere[] = 'r.department_id = ?'; $riskParams[] = $departmentId; }
if ($from) { $riskWhere[] = 'DATE(r.created_at) >= ?'; $riskParams[] = $from; }
if ($to) { $riskWhere[] = 'DATE(r.created_at) <= ?'; $riskParams[] = $to; }
$riskStmt = $pdo->prepare('SELECT r.id, r.risk_id, r.title, r.likelihood, r.impact, r.treatment_strategy, r.created_at, r.department_id, d.name department_name FROM risks r LEFT JOIN departments d ON d.id = r.department_id WHERE ' . implode(' AND ', $riskWhere) . ' ORDER BY r.created_at DESC');
$riskStmt->execute($riskParams);
$risks = $riskStmt->fetchAll();

$riskCounts = array_fill_keys($levels, 0);
$riskTreatment = array_fill_keys($treatmentOptions, 0);
$riskDepartments = [];
$riskDepartmentLinks = [];
$heatmap = [];
for ($i = 1; $i <= 5; $i++) $heatmap[$i] = array_fill(1, 5, 0);
foreach ($risks as $risk) {
    $riskLevel = getRiskLevel(calculateRiskScore((int) $risk['likelihood'], (int) $risk['impact']));
    if ($severity && $riskLevel !== $severity) continue;
    $riskCounts[$riskLevel]++;
    $riskTreatment[$risk['treatment_strategy']] = ($riskTreatment[$risk['treatment_strategy']] ?? 0) + 1;
    $heatmap[(int) $risk['likelihood']][(int) $risk['impact']]++;
    $department = $risk['department_name'] ?: 'Unassigned';
    $riskDepartments[$department] = ($riskDepartments[$department] ?? 0) + 1;
    if ($risk['department_id']) $riskDepartmentLinks[$department] = (int) $risk['department_id'];
}

$controls = ['Implemented' => 0, 'Partially Implemented' => 0, 'Not Implemented' => 0, 'Not Assessed' => 0];
$frameworkRows = [];
$findingStatus = ['Open' => 0, 'In Progress' => 0, 'Completed' => 0, 'Overdue' => 0];
$overdueOwners = [];
if ($auditAvailable) {
    try {
        $controlSql = "SELECT ac.status, a.framework FROM audit_checklists ac JOIN audits a ON a.id = ac.audit_id WHERE 1=1";
        $controlParams = [];
        if ($framework) { $controlSql .= ' AND a.framework = ?'; $controlParams[] = $framework; }
        $controlStmt = $pdo->prepare($controlSql); $controlStmt->execute($controlParams);
        foreach ($controlStmt as $row) {
            $status = ['Compliant' => 'Implemented', 'Partially Compliant' => 'Partially Implemented', 'Non-Compliant' => 'Not Implemented', 'Pending' => 'Not Assessed'][$row['status']] ?? 'Not Assessed';
            $controls[$status]++;
            $frameworkRows[$row['framework']][$status] = ($frameworkRows[$row['framework']][$status] ?? 0) + 1;
        }

        $findingSql = "SELECT f.status, f.due_date, u.username owner_name FROM audit_findings f LEFT JOIN users u ON u.id = f.assigned_to JOIN audits a ON a.id = f.audit_id WHERE 1=1";
        $findingParams = [];
        if ($framework) { $findingSql .= ' AND a.framework = ?'; $findingParams[] = $framework; }
        $findingStmt = $pdo->prepare($findingSql); $findingStmt->execute($findingParams);
        $today = date('Y-m-d');
        foreach ($findingStmt as $finding) {
            $closed = $finding['status'] === 'Closed';
            $overdue = !$closed && $finding['due_date'] && $finding['due_date'] < $today;
            $status = $closed ? 'Completed' : ($overdue ? 'Overdue' : ($finding['status'] === 'Under Remediation' ? 'In Progress' : 'Open'));
            $findingStatus[$status]++;
            if ($overdue && $finding['owner_name']) $overdueOwners[$finding['owner_name']] = ($overdueOwners[$finding['owner_name']] ?? 0) + 1;
        }
    } catch (PDOException $e) {
        $auditAvailable = false;
    }
}
arsort($overdueOwners);
$controlsAssessed = $controls['Implemented'] + $controls['Partially Implemented'] + $controls['Not Implemented'];
$implementationRate = $controlsAssessed ? round(($controls['Implemented'] / $controlsAssessed) * 100) : null;
$openFindings = $findingStatus['Open'] + $findingStatus['In Progress'] + $findingStatus['Overdue'];
$overdueFindings = $findingStatus['Overdue'];
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>
<div class="flex-1 flex flex-col min-w-0 overflow-hidden">
<?php require_once __DIR__ . '/../includes/navbar.php'; ?>
<main class="grc-dashboard flex-1 overflow-y-auto p-4 md:p-6 bg-white"><div class="max-w-7xl mx-auto space-y-6">
    <header class="flex flex-col xl:flex-row xl:items-end justify-between gap-4">
        <div><p class="text-xs uppercase tracking-[.18em] text-[#64748B] font-bold">Enterprise GRC</p><h1 class="text-2xl md:text-3xl font-bold mt-1">Command Center</h1><p class="text-sm text-[#64748B] mt-1">Current posture from active risks, audit findings and control checklist records.</p><p class="text-xs text-[#64748B] mt-2">Data as of <?= htmlspecialchars(date('d M Y H:i')) ?> UTC</p></div>
        <form method="get" class="flex flex-wrap gap-2 items-end bg-white border border-[#E2E8F0] rounded-lg p-3" aria-label="Dashboard filters">
            <label class="text-xs font-semibold">From<input type="date" name="from" value="<?= htmlspecialchars($from) ?>" class="block mt-1 text-sm border rounded-lg px-2 py-1.5"></label>
            <label class="text-xs font-semibold">To<input type="date" name="to" value="<?= htmlspecialchars($to) ?>" class="block mt-1 text-sm border rounded-lg px-2 py-1.5"></label>
            <label class="text-xs font-semibold">Framework<select name="framework" class="block mt-1 text-sm border rounded-lg px-2 py-2"><option value="">All frameworks</option><?php foreach ($frameworks as $item): ?><option value="<?= htmlspecialchars($item) ?>" <?= $framework === $item ? 'selected' : '' ?>><?= htmlspecialchars($item) ?></option><?php endforeach; ?></select></label>
            <label class="text-xs font-semibold">Department<select name="department_id" class="block mt-1 text-sm border rounded-lg px-2 py-2"><option value="">All departments</option><?php foreach ($departments as $department): ?><option value="<?= (int) $department['id'] ?>" <?= $departmentId == $department['id'] ? 'selected' : '' ?>><?= htmlspecialchars($department['name']) ?></option><?php endforeach; ?></select></label>
            <label class="text-xs font-semibold">Severity<select name="severity" class="block mt-1 text-sm border rounded-lg px-2 py-2"><option value="">All severities</option><?php foreach ($levels as $item): ?><option value="<?= $item ?>" <?= $severity === $item ? 'selected' : '' ?>><?= $item ?></option><?php endforeach; ?></select></label>
            <button class="bg-[#232426] text-white rounded-lg px-4 py-2 text-sm font-semibold">Apply</button>
        </form>
    </header>

    <section class="grid grid-cols-2 lg:grid-cols-6 gap-3" aria-label="Executive metrics">
    <?php $cards = [['Active risks', array_sum($riskCounts), 'activity'], ['Critical + high', $riskCounts['Critical'] + $riskCounts['High'], 'alert-triangle'], ['Controls assessed', $controlsAssessed, 'shield-check'], ['Implementation rate', $implementationRate === null ? '—' : $implementationRate . '%', 'check-circle'], ['Open findings', $openFindings, 'list-checks'], ['Overdue findings', $overdueFindings, 'clock-alert']]; foreach ($cards as $card): ?><article class="bg-white border border-[#E2E8F0] rounded-lg p-4"><div class="flex justify-between"><p class="text-[10px] uppercase tracking-wider font-bold text-[#64748B]"><?= $card[0] ?></p><i data-lucide="<?= $card[2] ?>" aria-hidden="true" class="w-4 h-4 text-[#0F172A]"></i></div><p class="text-2xl font-bold mt-2 tabular-nums"><?= $card[1] ?></p><?php if ($card[0] === 'Implementation rate'): ?><p class="text-[11px] text-[#64748B] mt-1">Implemented / assessed controls</p><?php endif; ?></article><?php endforeach; ?>
    </section>

    <section class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <article class="lg:col-span-2 bg-white border border-[#E2E8F0] rounded-lg p-5"><h2 class="font-bold">Risk severity distribution</h2><p class="text-xs text-[#64748B] mb-3">Active risks calculated from likelihood × impact. Select a segment or list item to open the register.</p><div class="flex flex-col md:flex-row items-center gap-5"><div class="h-64 w-full md:w-1/2"><canvas id="severityChart" role="img" aria-label="Risk severity distribution"></canvas></div><div class="w-full md:w-1/2 space-y-2" id="severityLegend"></div></div><noscript>Charts require JavaScript. Active risk count: <?= array_sum($riskCounts) ?>.</noscript></article>
        <article class="bg-white border border-[#E2E8F0] rounded-lg p-5"><h2 class="font-bold">Treatment strategy</h2><p class="text-xs text-[#64748B] mb-3">Select a segment to filter the risk register.</p><div class="flex flex-col items-center gap-3"><div class="h-52 w-full"><canvas id="treatmentChart" role="img" aria-label="Risk treatment distribution"></canvas></div><div class="w-full space-y-2" id="treatmentLegend"></div></div></article>
    </section>

    <section class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <article class="bg-white border border-[#E2E8F0] rounded-lg p-5"><h2 class="font-bold">Risk heatmap</h2><p class="text-xs text-[#64748B] mb-4">Counts by likelihood (rows) and impact (columns). Color shows standardized risk score even when count is zero.</p><div class="grid grid-cols-6 gap-1 text-center text-xs"><div></div><?php for ($i = 1; $i <= 5; $i++): ?><div class="font-bold text-[#64748B]">I<?= $i ?></div><?php endfor; ?><?php for ($likelihood = 5; $likelihood >= 1; $likelihood--): ?><div class="font-bold text-[#64748B] py-4">L<?= $likelihood ?></div><?php for ($impact = 1; $impact <= 5; $impact++): $count = $heatmap[$likelihood][$impact]; $score = $likelihood * $impact; ?><a href="<?= htmlspecialchars(dashboardRiskUrl(['likelihood' => $likelihood, 'impact' => $impact])) ?>" class="rounded py-4 font-bold text-white tabular-nums" style="background-color: <?= heatmapColor($score, $count > 0) ?>" aria-label="Likelihood <?= $likelihood ?> impact <?= $impact ?>, score <?= $score ?>: <?= $count ?> risks"><?= $count ?></a><?php endfor; ?><?php endfor; ?></div></article>
        <article class="bg-white border border-[#E2E8F0] rounded-lg p-5"><h2 class="font-bold">Risk posture by department</h2><p class="text-xs text-[#64748B] mb-3">Select a bar to open that department in the risk register.</p><div class="h-64"><canvas id="departmentChart" role="img" aria-label="Active risks by department"></canvas></div></article>
    </section>

    <section class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <article class="lg:col-span-2 bg-white border border-[#232426]/10 rounded-xl p-5"><h2 class="font-bold">Control implementation status</h2><p class="text-xs text-[#232426]/55 mb-3">Audit checklist records only; this is not a certification claim.</p><?php if (!$auditAvailable): ?><div class="empty-state">Audit and control tables are not available.</div><?php elseif (!$controlsAssessed && !$controls['Not Assessed']): ?><div class="empty-state">No control assessment records match the selected filters.</div><?php else: ?><div class="h-64"><canvas id="controlChart" role="img" aria-label="Control implementation status"></canvas></div><?php endif; ?></article>
        <article class="bg-white border border-[#232426]/10 rounded-xl p-5"><h2 class="font-bold">Finding remediation status</h2><p class="text-xs text-[#232426]/55 mb-3">Open findings requiring remediation, including dynamically calculated overdue findings.</p><?php if (!$auditAvailable): ?><div class="empty-state">Finding data is unavailable.</div><?php else: ?><div class="h-64"><canvas id="findingChart" role="img" aria-label="Finding remediation status"></canvas></div><?php endif; ?></article>
    </section>

    <section class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <article class="bg-white border border-[#232426]/10 rounded-xl p-5"><h2 class="font-bold">Framework assessment records</h2><p class="text-xs text-[#232426]/55 mb-3">Recorded checklist statuses by audit framework. Applicable requirement totals are not present, so this is not a coverage or certification percentage.</p><?php if (!$frameworkRows): ?><div class="empty-state">No framework assessment records available.</div><?php else: ?><div class="h-64"><canvas id="frameworkChart" role="img" aria-label="Framework assessment record statuses"></canvas></div><?php endif; ?></article>
        <article class="bg-white border border-[#232426]/10 rounded-xl p-5"><h2 class="font-bold">Overdue findings by owner</h2><?php if (!$overdueOwners): ?><div class="empty-state">No overdue assigned findings.</div><?php else: ?><div class="space-y-3"><?php foreach (array_slice($overdueOwners, 0, 6, true) as $owner => $count): ?><a href="<?= BASE_URL ?>/modules/audits/index.php" class="flex justify-between text-sm border-b border-slate-100 pb-2 hover:text-[#EF6351]"><span><?= htmlspecialchars($owner) ?></span><b class="text-red-600"><?= $count ?></b></a><?php endforeach; ?></div><?php endif; ?></article>
    </section>

    <section class="grid grid-cols-1 lg:grid-cols-2 gap-6"><article class="bg-white border border-[#E2E8F0] rounded-lg p-5"><h2 class="font-bold">Historical risk trend</h2><p class="text-sm text-[#64748B] mt-2">Unavailable: the current schema stores risk creation and update timestamps but no risk-state history or assessment snapshots. A trend would be misleading without that history.</p></article><article class="bg-white border border-[#E2E8F0] rounded-lg p-5"><h2 class="font-bold">Evidence analytics</h2><p class="text-sm text-[#64748B] mt-2">Unavailable: no evidence table or evidence-to-control relationship exists in the current schema, so verification, expiry and review metrics are not calculated.</p></article></section>
</div></main></div>
<style>
.grc-dashboard, .grc-dashboard .text-\[\#232426\] { color:#0F172A; }
.grc-dashboard article { box-shadow:none; border-radius:8px; border-color:#E2E8F0; }
.grc-dashboard .text-\[\#232426\]\/55, .grc-dashboard .text-\[\#232426\]\/60, .grc-dashboard .text-\[\#232426\]\/50 { color:#64748B; }
.empty-state{padding:4rem 1rem;text-align:center;color:#64748B;font-size:.875rem}
</style>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
const riskColors = ['#EF4444', '#F97316', '#EAB308', '#64748B'];
const neutralColors = ['#0F172A', '#334155', '#64748B', '#CBD5E1'];
const chartLinks = { severity: <?= json_encode(array_map(fn($level) => dashboardRiskUrl(['level' => $level]), $levels)) ?>, treatment: <?= json_encode(array_map(fn($item) => dashboardRiskUrl(['treatment' => $item]), $treatmentOptions)) ?>, department: <?= json_encode(array_map(fn($id) => dashboardRiskUrl(['department_id' => $id]), array_values($riskDepartmentLinks))) ?> };
const centerText = { id: 'centerText', afterDraw(chart) { if (chart.config.type !== 'doughnut') return; const {ctx, chartArea} = chart; const total = chart.data.datasets[0].data.reduce((sum, value) => sum + Number(value), 0); ctx.save(); ctx.font = '700 28px Inter, sans-serif'; ctx.fillStyle = '#0F172A'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle'; ctx.fillText(total, (chartArea.left + chartArea.right) / 2, (chartArea.top + chartArea.bottom) / 2); ctx.restore(); } };
Chart.register(centerText);
function makeLegend(id, labels, values, links, colors) { const el = document.getElementById(id); if (!el) return; const total = values.reduce((sum, value) => sum + Number(value), 0); el.innerHTML = labels.map((label, index) => `<a href="${links[index]}" class="flex items-center justify-between gap-3 text-sm border-b border-[#E2E8F0] pb-2 hover:bg-slate-50"><span class="flex items-center gap-2"><i class="w-2.5 h-2.5 rounded-full" style="background:${colors[index % colors.length]}"></i>${label}</span><span class="tabular-nums font-semibold">${values[index]} <span class="font-normal text-[#64748B]">(${total ? Math.round(values[index] / total * 100) : 0}%)</span></span></a>`).join(''); }
function drawChart(id, type, labels, values, colors, linkSet, stacked = false, integerTicks = true) {
    const canvas = document.getElementById(id); if (!canvas) return;
    new Chart(canvas, { type, data: { labels, datasets: type === 'bar' && stacked ? values : [{ data: values, backgroundColor: colors, borderColor: '#fff', borderWidth: 2, borderRadius: 5 }] }, options: { responsive: true, maintainAspectRatio: false, indexAxis: type === 'bar' ? 'y' : undefined, plugins: { legend: { display: false } }, scales: type === 'bar' ? { x: { beginAtZero: true, stacked, ticks: integerTicks ? { precision: 0, stepSize: 1 } : {} }, y: { stacked, grid: { display: false } } } : undefined, onClick: (_, elements) => { if (elements.length && linkSet?.[elements[0].index]) window.location.href = linkSet[elements[0].index]; } } });
}
drawChart('severityChart', 'doughnut', <?= json_encode($levels) ?>, <?= json_encode(array_values($riskCounts)) ?>, riskColors, chartLinks.severity); makeLegend('severityLegend', <?= json_encode($levels) ?>, <?= json_encode(array_values($riskCounts)) ?>, chartLinks.severity, riskColors);
drawChart('treatmentChart', 'doughnut', <?= json_encode($treatmentOptions) ?>, <?= json_encode(array_values($riskTreatment)) ?>, neutralColors, chartLinks.treatment); makeLegend('treatmentLegend', <?= json_encode($treatmentOptions) ?>, <?= json_encode(array_values($riskTreatment)) ?>, chartLinks.treatment, neutralColors);
drawChart('departmentChart', 'bar', <?= json_encode(array_keys($riskDepartments)) ?>, <?= json_encode(array_values($riskDepartments)) ?>, ['#0F172A'], chartLinks.department);
<?php if ($auditAvailable): ?>
drawChart('controlChart', 'bar', <?= json_encode(array_keys($controls)) ?>, <?= json_encode(array_values($controls)) ?>, ['#0F172A']);
drawChart('findingChart', 'bar', <?= json_encode(array_keys($findingStatus)) ?>, <?= json_encode(array_values($findingStatus)) ?>, ['#0F172A']);
<?php if ($frameworkRows): $frameworkLabels = array_keys($frameworkRows); $frameworkStatuses = array_keys($controls); ?>
new Chart(document.getElementById('frameworkChart'), { type: 'bar', data: { labels: <?= json_encode($frameworkLabels) ?>, datasets: <?= json_encode(array_map(function ($status) use ($frameworkRows, $frameworkLabels) { $colors = ['Implemented' => '#0F172A', 'Partially Implemented' => '#334155', 'Not Implemented' => '#64748B', 'Not Assessed' => '#CBD5E1']; return ['label' => $status, 'data' => array_map(fn($framework) => $frameworkRows[$framework][$status] ?? 0, $frameworkLabels), 'backgroundColor' => $colors[$status]]; }, $frameworkStatuses)) ?> }, options: { responsive: true, maintainAspectRatio: false, indexAxis: 'y', plugins: { legend: { display: true } }, scales: { x: { beginAtZero: true, stacked: true, ticks: { precision: 0, stepSize: 1 } }, y: { stacked: true, grid: { display: false } } } } });
<?php endif; endif; ?>
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
