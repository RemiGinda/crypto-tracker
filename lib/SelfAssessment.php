<?php
/**
 * The Self Assessment report: a year's figures from the Tax page set against the boxes of the UK tax return, with the workings.
 * Reads the summary the Tax page uses and changes no figures. It's a guide to copy from. Nothing is sent to HMRC.
 */
class SelfAssessment
{
    /**
     * Box numbers and names change between years, so each year has its own, read from HMRC's published SA100 and SA108 on 29 December 2026.
     * Never copy a year forward: add one only once its form is on GOV.UK. A tax year's form is named after the year it ends in.
     */
    const PUB = 'https://assets.publishing.service.gov.uk/media/';
    const OTHER = ['section' => 'Other property, assets and gains', 'page' => 'CG 1', 'count' => '14', 'proceeds' => '15', 'costs' => '16', 'gains' => '17', 'losses' => '19', 'code' => '20', 'rtt' => '21', 'rttTax' => '22'];
    const CRYPTO = ['section' => 'Cryptoassets', 'page' => 'CG 1', 'count' => '13.1', 'proceeds' => '13.2', 'costs' => '13.3', 'gains' => '13.4', 'losses' => '13.5', 'code' => '13.6', 'rtt' => '13.7', 'rttTax' => '13.8'];
    const FORMS = [
        2022 => ['cg' => self::OTHER, 'docs' => ['SA100 tax return' => '68dcfbf649e17d00a56ffc69/SA100_tax_return_English_2023.pdf', 'SA150 tax return notes' => '68dcfbf68c1db6022d0c9f7b/SA150_Notes_2023.pdf', 'SA108 capital gains pages' => '642ae09bddf8ad0013ac0c7e/SA108_2023.pdf', 'SA108 notes' => '65cf59050f4eb10011a9817c/SA108_Notes_2023.pdf']],
        2023 => ['cg' => self::OTHER, 'docs' => ['SA100 tax return' => '68dcfbf749e17d00a56ffc6a/SA100_2024.pdf', 'SA150 tax return notes' => '68dcfbf6dadf7616351e4c9b/SA150_Notes_2024.pdf', 'SA108 capital gains pages' => '660bbb40f9ab417b75eea375/sa108_2024.pdf', 'SA108 notes' => '660bbb5e91a3206e4382b06b/SA108_Notes_2024.pdf']],
        2024 => ['cg' => self::CRYPTO, 'docs' => ['SA100 tax return' => '69c14eb7bb0dfe55b83e4bac/SA100-2025.pdf', 'SA150 tax return notes' => '69c14ed57e02b81c0d1c7674/SA150-Notes-2025.pdf', 'SA108 capital gains pages' => '67e160d5d8e313b503358cc8/sa108-2025.pdf', 'SA108 notes' => '67e1612564220b68ed6a7009/SA108-Notes-2025.pdf']],
        2025 => ['cg' => self::CRYPTO, 'docs' => ['SA100 tax return' => '69c14d07cfa346b9d4704a8d/SA100-2026.pdf', 'SA150 tax return notes' => '6a9ea8a5df4246cf45e469e0/SA150_Notes_2026.pdf', 'SA108 capital gains pages' => '69bd8990cfa346b9d47049e4/SA108-2026.pdf', 'SA108 notes' => '6a02e5df4fb0713aa63ea77c/SA108-Notes-2026.pdf']],
    ];
    const GUIDES = [
        'Tax when you receive cryptoassets' => 'https://www.gov.uk/guidance/check-if-you-need-to-pay-tax-when-you-receive-cryptoassets',
        'Tax when you sell cryptoassets' => 'https://www.gov.uk/guidance/check-if-you-need-to-pay-tax-when-you-sell-cryptoassets',
        'Staking and Income Tax (CRYPTO21200)' => 'https://www.gov.uk/hmrc-internal-manuals/cryptoassets-manual/crypto21200',
        'The £1,000 allowance' => 'https://www.gov.uk/guidance/tax-free-allowances-on-property-and-trading-income',
        'Claiming capital losses' => 'https://www.gov.uk/capital-gains-tax/losses',
        'Deadlines' => 'https://www.gov.uk/self-assessment-tax-returns/deadlines',
        'Changing a return you sent' => 'https://www.gov.uk/self-assessment-tax-returns/corrections',
    ];
    const ALLOWANCE = 1000; // trading and miscellaneous income together

    public static function years(App $app): array
    {
        $ys = [Engine::taxYear(App::today())];
        foreach ($app->r['disposals'] as $d) $ys[] = $d['taxYear'];
        foreach ($app->r['income'] as $i) $ys[] = Engine::taxYear($i['day']);
        $ys = array_values(array_unique($ys)); rsort($ys);
        return $ys;
    }
    /** HMRC wants whole pounds: income rounded down, costs up. Pence first, so a stray millionth can't add a pound. */
    public static function down(float $n): int { return (int)floor(round($n, 2)); }
    public static function up(float $n): int { return (int)ceil(round($n, 2)); }

    public static function estimated(array $d, array $notes): bool
    {
        foreach ($d['txIds'] as $id) if (stripos((string)($notes[$id] ?? ''), 'estimated') !== false) return true;
        return false;
    }
    /** The year's totals over some of its disposals, added up the same way as Engine::yearSummary. */
    public static function totals(array $ds): array
    {
        $t = ['count' => count($ds), 'proceeds' => 0.0, 'costs' => 0.0, 'gains' => 0.0, 'losses' => 0.0, 'net' => 0.0];
        foreach ($ds as $d) { $t['proceeds'] += $d['proceeds']; $t['costs'] += $d['cost'] + $d['fees']; $t['gains'] += max(0.0, $d['gain']); $t['losses'] += max(0.0, -$d['gain']); }
        $t['net'] = $t['gains'] - $t['losses'];
        return $t;
    }
    /** Whether the capital gains pages are needed: 'must', 'claim' (only to claim the losses) or 'no'. */
    public static function need(array $t, array $s): string
    {
        return $t['gains'] > $s['aea'] || $t['proceeds'] > $s['reportLimit'] ? 'must' : ($t['net'] < -0.004 ? 'claim' : 'no');
    }
}

/** The page itself. In private mode it asks first, because a report full of dots is no use. */
function view_selfassessment(App $app, array $g, bool $reveal): string
{
    $ys = SelfAssessment::years($app); $now = $ys[0]; $year = (int)($g['year'] ?? $now); if (!in_array($year, $ys, true)) $year = $now;
    $label = Engine::taxYearLabel($year); $back = '<a class="btn" href="' . e(url(['page' => 'tax', 'year' => $year])) . '">Back to Tax</a>';
    if ($app->store->get('private', false) && !$reveal) {
        return '<section class="card narrow stack"><h2>Private mode is on</h2><p>The ' . $label . ' report shows every amount in full, on screen and in print. Only this page opens up, and only until you leave or reload it.</p><div class="row">' . act('reveal', 'Show the report', 'btn primary', ['year' => $year]) . $back . '</div></section>';
    }
    $today = App::today(); $s = Engine::yearSummary($app->r, $year, $app->band()); $notes = array_column($app->txs, 'note', 'id'); $txs = array_column($app->txs, null, 'id');
    $form = SelfAssessment::FORMS[$year] ?? null; $b = $form['cg'] ?? null; $running = $year === $now; $ends = $year + 1; $hy = $year . '-' . substr((string)$ends, 2);
    $est = array_values(array_filter($s['disposals'], function ($d) use ($notes) { return SelfAssessment::estimated($d, $notes); }));
    $sure = SelfAssessment::totals(array_values(array_filter($s['disposals'], function ($d) use ($notes) { return !SelfAssessment::estimated($d, $notes); })));
    $need = SelfAssessment::need($s, $s); $file = ($year + 2) . '-01-31'; $fix = ($year + 3) . '-01-31'; $claim = ($year + 5) . '-04-05';
    $past = $today > $file; $sent = $past || in_array($year, $app->reportedYears(), true);
    $inc = array_values(array_filter($app->r['income'], function ($x) use ($year) { return Engine::taxYear($x['day']) === $year; }));
    $cap = SelfAssessment::ALLOWANCE; $whole = function (int $n) { return pv('£' . number_format($n)); };
    $blank = function (string $l) { return '<input class="blank" autocomplete="off" aria-label="' . $l . '">'; };

    // ---- the bar, then what this is
    $opts = []; foreach ($ys as $y) $opts[$y] = 'Tax year ' . Engine::taxYearLabel($y);
    $h = '<div class="row noprint" style="justify-content:space-between"><div class="row">' . $back . '<form method="get" action="index.php" class="inline"><input type="hidden" name="page" value="report">' . select('year', $opts, $year, 'aria-label="Tax year" data-submit') . '<noscript><button class="btn">Go</button></noscript></form></div><div class="row"><button class="btn" data-print="workings" data-title="Crypto workings ' . $hy . '">Print workings only</button><button class="btn primary" data-print="all" data-title="Self Assessment guide ' . $hy . '">Print or save as PDF</button></div></div>';
    $h .= '<section class="card guide stack"><h2 class="big">Self Assessment guide, ' . $label . '</h2><p>Your crypto figures for 6 April ' . $year . ' to 5 April ' . $ends . ', and where each one goes on the tax return. Copy them in yourself. This isn\'t an HMRC form and nothing is sent.</p>';
    if ($running) $h .= '<p><b>Provisional: this tax year is still running.</b> Figures can change until 5 April ' . $ends . ', and for 30 days after it if you buy back a coin you sold. The return is due by ' . dmy($file) . '.</p>';
    elseif ($sent) $h .= '<p><b>Use this as a check against the return you sent.</b> ' . ($past ? 'The deadline for ' . $label . ' was ' . dmy($file) . '. ' : 'You marked ' . $label . ' as reported. ') . ($today <= $fix ? 'You can correct that return until ' . dmy($fix) . '.' : 'It\'s too late to change it online. If something is wrong, write to HMRC or ask an accountant.') . '</p>';
    else $h .= '<p><b>File online and pay by ' . dmy($file) . '.</b></p>';
    if (!$form) $h .= '<p><b>No box numbers for ' . $label . '.</b> ' . ($year > max(array_keys(SelfAssessment::FORMS)) ? 'HMRC hadn\'t published this year\'s form when this page was last updated, on 29 December 2026. Boxes change between years, so they\'re left out rather than guessed.' : 'HMRC no longer lists this year\'s form with the current ones, so its boxes were never checked.') . '</p>';
    $h .= '</section>';

    // ---- what could make the figures wrong
    $w = [];
    if ($est) {
        $rows = ''; foreach (['Number of disposals' => 'count', 'Disposal proceeds' => 'proceeds', 'Allowable costs' => 'costs', 'Gains' => 'gains', 'Losses' => 'losses', 'Net' => 'net'] as $l => $k) $rows .= "<tr><td>$l</td><td class=\"n\">" . ($k === 'count' ? $s[$k] : pgbp($s[$k])) . '</td><td class="n">' . ($k === 'count' ? $sure[$k] : pgbp($sure[$k])) . '</td></tr>';
        $w[] = '<b>' . count($est) . ' of the ' . plural($s['count'], 'disposal rests', 'disposals rest') . ' on estimated amounts.</b> The boxes below include them. Get the exact amounts, or have the estimate checked, before you file.<div class="tw"><table class="mini"><thead><tr><th></th><th class="n">With them</th><th class="n">Without them</th></tr></thead><tbody>' . $rows . '</tbody></table></div><span class="small muted">"Without" leaves those disposals out and keeps everything else the same. ' . (SelfAssessment::need($sure, $s) === $need ? 'Whether you need the capital gains pages is the same either way.' : 'It also changes whether you need the capital gains pages.')
            . (abs(max(0.0, $sure['net'] - $s['aea']) - $s['taxable']) > 0.004 ? ' <b>The taxable gain would be ' . pgbp(max(0.0, $sure['net'] - $s['aea'])) . ' instead of ' . pgbp($s['taxable']) . '.</b>' : '') . '</span>';
    }
    $w[] = '<b>Check that all your income is here.</b> The report only knows what\'s in this tracker. Add any rewards you left out or never imported. Rewards that have built up but haven\'t been paid out, such as those still inside a validator, aren\'t counted either. Ask an accountant whether they count as received.';
    $w[] = '<b>Only crypto is here.</b> Other casual or self-employed income, gains on shares or property, and losses from earlier years all change the answer. There are spaces for them below.';
    if ($x = array_filter($s['disposals'], function ($d) { return $d['missing'] > 0; })) $w[] = '<b>' . plural(count($x), 'disposal has', 'disposals have') . ' no matching purchase.</b> The missing part is counted at no cost, so the gain is probably too high: ' . implode(', ', array_map(function ($d) { return e($d['asset']) . ' on ' . dmy($d['day']); }, $x)) . '.';
    if ($n = count(array_unique(array_column(array_filter($app->r['needs'], function ($n) use ($year) { return Engine::taxYear($n['day']) === $year; }), 'txId')))) $w[] = '<b>' . plural($n, 'transaction has', 'transactions have') . ' no price yet</b> and ' . ($n === 1 ? 'counts' : 'count') . ' as £0 here. Press Update prices, or type the value in.';
    if ($x = array_unique(array_column(array_filter($app->txs, function ($t) use ($year) { return $t['type'] === 'unclaimed' && Engine::taxYear(Engine::ukDay($t['date'])) <= $year; }), 'outAsset'))) $w[] = '<b>Lost ' . e(implode(', ', $x)) . ' isn\'t included.</b> No tax loss is counted until you claim it with HMRC.';
    if ($running && !$app->demo && ($n = $app->activity()->count('ask'))) $w[] = '<b>' . plural($n, 'wallet transaction is', 'wallet transactions are') . ' waiting for your answer</b> and not counted yet. <a href="' . e(url(['page' => 'activity'])) . '">Answer them</a>';
    $h .= '<section class="report check guide"><h2>Before you copy anything</h2><ul class="points"><li>' . implode('</li><li>', $w) . '</li></ul></section>';

    $th = '<div class="tw"><table class="boxes"><thead><tr><th>Box</th><th>Name on the form</th><th class="n">Enter</th><th>Where it comes from</th></tr></thead><tbody>';
    $row = function (?string $box, string $name, string $enter, string $why) { return '<tr><td class="nw"><b>' . ($box ?? '–') . '</b></td><td>' . $name . '</td><td class="n"><b>' . $enter . '</b></td><td class="small">' . $why . '</td></tr>'; };

    // ---- step 1: opening the right sections
    $says = ['must' => ['Yes', 'You need the capital gains pages.'], 'claim' => ['Yes, to claim your losses', 'You don\'t have to fill in the capital gains pages, but the losses only count against future gains if you claim them.'], 'no' => ['No, if this is all you sold', 'You don\'t need the capital gains pages for these figures.']][$need];
    $over = $s['income'] > $cap; $left = $cap - $s['income'];
    $h .= '<section class="card guide stack"><h2>1. Open the right sections</h2><p>The online return starts by asking what applies to you, and only shows the sections you say yes to. The steps below follow the paper form. Online, the names are the same but the screens can come in a different order.</p>' . $th
        . $row($form ? 'Q 7' : null, 'Capital Gains Tax summary' . ($form ? '<div class="small muted">SA100 page TR 2</div>' : ''), $says[0], $says[1])
        . $row($form ? '17' : null, 'Other taxable income' . ($form ? '<div class="small muted">SA100 page TR 3</div>' : ''), $over ? 'Yes' : 'Only if you have more', $over ? 'Crypto income is over ' . gbp($cap, 0) . '.' : 'Crypto income is ' . pgbp($left) . ' under the ' . gbp($cap, 0) . ' limit it shares with your other trading and casual income.') . '</tbody></table></div><p class="small muted">HMRC wants whole pounds. Its rule is to round income down and costs up, so the boxes can differ by a pound from the exact figures beside them.</p></section>';

    // ---- step 2: income
    $h .= '<section class="card guide stack"><h2>2. Crypto income</h2><p>Staking and other rewards came to <b>' . pgbp($s['income']) . '</b>, from ' . plural(count($inc), 'payment', 'payments') . ' valued in pounds on the day received. HMRC taxes this as miscellaneous income unless it amounts to a trade.</p>'
        . '<p class="fill">Tracker ' . pgbp($s['income']) . ' + other casual or self-employed income £' . $blank('Other income') . ' = £' . $blank('Total income') . '</p>'
        . '<p><b>If that total is ' . gbp($cap, 0) . ' or less,</b> leave these boxes empty. HMRC says it\'s exempt and doesn\'t need reporting, except income from people or companies connected to you.</p>'
        . '<p><b>If it\'s more,</b> choose one of these. You can\'t use both. The allowance usually helps when your costs are under ' . gbp($cap, 0) . ', and costs when they\'re higher.</p>'
        . '<div class="tw"><table class="boxes"><thead><tr><th>Box</th><th>Name on the form</th><th class="n">With the allowance</th><th class="n">With your costs</th></tr></thead><tbody>'
        . '<tr><td><b>' . ($form ? '17' : '–') . '</b></td><td>Other taxable income, before expenses and tax taken off</td><td class="n"><b>' . ($over ? $whole(SelfAssessment::down($s['income'] - $cap)) : 'Total less ' . gbp($cap, 0)) . '</b></td><td class="n"><b>' . $whole(SelfAssessment::down($s['income'])) . '</b></td></tr>'
        . '<tr><td><b>' . ($form ? '18' : '–') . '</b></td><td>Total amount of allowable expenses</td><td class="n">Leave empty</td><td class="n">£' . $blank('Allowable expenses') . '</td></tr>'
        . '<tr><td><b>' . ($form ? '19' : '–') . '</b></td><td>' . ($form ? 'Any tax taken off box 17' : 'Any tax already taken off it') . '</td><td class="n">Leave empty</td><td class="n">Leave empty</td></tr>'
        . '<tr><td><b>' . ($form ? '21' : '–') . '</b></td><td>' . ($form ? 'Description of income in boxes 17 and 20' : 'Description of the income') . '</td><td class="small wrap">Cryptoasset staking and other rewards. ' . gbp($cap, 0) . ' trading income allowance claimed.</td><td class="small wrap">Cryptoasset staking and other rewards.</td></tr></tbody></table></div>'
        . '<p class="small muted">Add any other miscellaneous income to ' . ($form ? 'box 17' : 'the first box') . ' too. If you already used some of the ' . gbp($cap, 0) . ' against self-employment, only the rest is left here. Don\'t count a cost here that\'s already in your capital gains figures, such as a network fee.</p></section>';

    // ---- step 3: capital gains
    $lim = 'gains before losses over ' . gbp($s['aea'], 0) . ', or sales over ' . gbp($s['reportLimit'], 0);
    $h .= '<section class="card guide stack"><h2>3. Capital gains' . ($b ? ', ' . $b['section'] : '') . '</h2><p><b>' . $says[1] . '</b> HMRC asks for them when you have ' . $lim . ', counting everything you sold and not only crypto. You had gains of ' . pgbp($s['gains']) . ' and sales of ' . pgbp($s['proceeds']) . ' here.' . ($need !== 'must' && ($s['gains'] > $s['aea'] * 0.9 || $s['proceeds'] > $s['reportLimit'] * 0.9) ? ' <b>That\'s close to a limit, so a small correction could change the answer.</b>' : '') . '</p>'
        . ($need === 'no' ? '<p class="small muted">The figures are here anyway, in case you need them.</p>' : '') . $th;
    $cg = [['count', 'Number of disposals', (string)$s['count'], 'Each coin counts once a day, however many trades you made.'],
        ['proceeds', 'Disposal proceeds', $whole(SelfAssessment::down($s['proceeds'])), pgbp($s['proceeds']) . '. What you received, or the market value if no cash changed hands.'],
        ['costs', 'Allowable costs (including purchase price)', $whole(SelfAssessment::up($s['costs'])), pgbp($s['costs']) . '. What the coins cost, plus fees.'],
        ['gains', 'Gains in the year, before losses', $whole(SelfAssessment::down($s['gains'])), pgbp($s['gains']) . '. Don\'t take off the ' . gbp($s['aea'], 0) . ' allowance. HMRC does that.'],
        ['losses', 'Losses in the year', $whole(SelfAssessment::up($s['losses'])), pgbp($s['losses']) . '. Enter it without a minus sign.'],
        ['code', 'If you\'re making any claim or election, put the relevant code in the box', 'Leave empty', 'Only for special claims, such as NVC for coins that became worthless.'],
        ['rtt', 'Total gains or losses reported on Real Time Transaction returns', 'Leave empty', 'Only if you already reported a sale through HMRC\'s real time service.'],
        ['rttTax', 'Tax on those gains already paid', 'Leave empty', 'The same.']];
    foreach ($cg as [$k, $name, $enter, $why]) $h .= $row($b[$k] ?? null, $name, $enter, $why);
    $h .= '</tbody></table></div>' . ($b ? '<p class="small muted">SA108 page ' . $b['page'] . '.' . ($b['section'] === 'Cryptoassets' ? '' : ' That year\'s form had no section for crypto, so it goes under ' . $b['section'] . '.') . '</p>' : '') . '</section>';

    // ---- step 4: losses, and the rate change part way through 2024/25
    $spare = max(0.0, $s['net'] - $s['aea']); $lost = max(0.0, -$s['net']);
    $h .= '<section class="card guide stack"><h2>4. Losses and adjustments</h2><p class="fill">Unused losses you\'ve claimed from earlier years: £' . $blank('Losses brought forward') . '</p><p class="small muted">Look for losses available to be carried forward on your last return' . ($form ? ', box 47' : '') . '. Losses you never claimed don\'t count, but you can still claim one within 4 years of the end of its tax year.</p>' . $th
        . $row($form ? '45' : null, 'Losses brought forward and used in-year', $spare > 0 ? 'Up to ' . $whole(SelfAssessment::up($spare)) : 'Leave empty', $spare > 0 ? 'Only enough to bring your gains down to the ' . gbp($s['aea'], 0) . ' allowance.' : 'These gains are already within the ' . gbp($s['aea'], 0) . ' allowance.')
        . $row($form ? '47' : null, 'Losses available to be carried forward', $lost > 0.004 ? $whole(SelfAssessment::up($lost)) . ' + unused' : 'Unused only', ($lost > 0.004 ? pgbp($lost) . ' left from this year, plus' : 'Only') . ' earlier claimed losses you haven\'t used.');
    if (isset($s['rules']['before'])) {
        $was = $s['rules']['before']['rates'][$app->band() === 'basic' ? 0 : 1]; $more = max(0.0, $s['tax'] - $s['taxable'] * $was / 100);
        $h .= $row('51', 'Adjustments to Capital Gains Tax', $more > 0.004 ? 'About ' . pgbp($more) : 'Leave empty', 'Rates rose on ' . dmy($s['rules']['before']['date']) . ' and HMRC\'s own calculation misses it. ' . ($more > 0.004 ? 'This is the extra tax at the rate chosen on the Tax page. Check it with HMRC\'s calculator.' : 'There\'s no taxable gain here, so nothing to add.'));
    }
    $h .= '</tbody></table></div>' . ($form ? '<p class="small muted">SA108 page CG 3' . (isset($s['rules']['before']) ? ', with box 51 on page CG 4' : '') . '.</p>' : '')
        . ($s['net'] < -0.004 ? '<p><b>Claim this year\'s losses by ' . dmy($claim) . '.</b> ' . ($today > $claim ? 'That date has passed.' : 'You can do it on the return, or in a letter to HMRC.') . '</p>' : '') . '</section>';

    // ---- step 5: the words HMRC asks for
    $market = count(array_filter($s['disposals'], function ($d) use ($txs) {
        foreach ($d['txIds'] as $id) { $t = $txs[$id] ?? null; if ($t && ($d['asset'] === ($t['outAsset'] ?? '') || $d['asset'] === ($t['feeAsset'] ?? '')) && !Engine::isFiat($t['inAsset'] ?? '') && !Engine::isFiat($t['outAsset'] ?? '')) return true; }
        return false;
    }));
    $say = 'Gains and losses are worked out for each cryptoasset using the same day, 30 day and section 104 pool rules. My computations are attached.';
    if ($market) $say .= ' Where no cash changed hands (' . $market . ' of ' . plural($s['count'], 'disposal', 'disposals') . '), proceeds are the market value in pounds on the day.';
    if ($s['net'] < -0.004) $say .= ' Please accept this as notice of my allowable losses of ' . $whole(SelfAssessment::up($s['losses'])) . ' for ' . $hy . '.';
    if ($est) $say .= ' These disposals use estimated amounts: ' . implode(', ', array_map(function ($d) { return e($d['asset']) . ' on ' . dmy($d['day']); }, $est)) . '. [Say why they are estimated and how you worked them out.]';
    $h .= '<section class="card guide stack"><h2>5. Any other information</h2><p>Only needed if you fill in the capital gains pages.</p>' . $th
        . $row($form ? '53' : null, 'If your computations include any estimates or valuations, put \'X\' in the box', $est || $market ? 'X' : 'Leave empty', $est ? 'Some amounts are estimated.' : ($market ? 'Some proceeds are market values, not cash.' : 'Every sale here was for cash.'))
        . $row($form ? '54' : null, 'Please give any other information in this space', 'See below', 'A draft to change as you need.') . '</tbody></table></div>' . ($form ? '<p class="small muted">SA108 page CG 4.</p>' : '') . '<blockquote>' . $say . '</blockquote>'
        . ($est ? '<p class="small muted">If you expect to replace the estimates with exact amounts later, HMRC calls them provisional. Then also put \'X\' in ' . ($form ? 'box 20 on SA100 page TR 8' : 'the provisional figures box') . ', and say when you\'ll have the final ones.</p>' : '') . '</section>';

    $h .= '<section class="card guide stack"><h2>6. Attach your workings and check</h2><ul class="points"><li>If you fill in the capital gains pages, HMRC wants your computations too. Press Print workings only, save as PDF, and attach that file. Keep this guide for yourself.</li><li>Check the totals on HMRC\'s last screen against the boxes above before you send it.</li><li>Keep your records. HMRC can ask for dates, amounts, pound values and wallet details.</li></ul></section>';

    // ---- the workings, which can go to HMRC on their own
    $h .= '<section class="card workings"><div class="card-head"><h2 class="big">Cryptoasset workings, ' . $label . '</h2><span class="small muted">Prepared ' . dmy($today) . ($running ? ', provisional' : '') . '</span></div><p class="fill">Name ' . $blank('Name') . ' UTR ' . $blank('Unique Taxpayer Reference') . '</p><p class="small">All amounts are in pounds sterling. Each disposal is matched first with coins bought the same day, then with coins bought in the next 30 days, then with the section 104 pool at average cost.</p>';
    $h .= '<h3>Disposals</h3>';
    if (!$s['count']) $h .= '<p class="muted">No disposals in this tax year.</p>';
    else {
        $h .= '<div class="tw"><table class="work"><thead><tr><th>Date</th><th>Coin</th><th class="n">Quantity</th><th class="n">Proceeds</th><th class="n">Cost</th><th class="n">Fees</th><th class="n">Gain or loss</th><th>Matching</th></tr></thead><tbody>';
        foreach ($s['disposals'] as $d) {
            $m = ''; foreach ($d['matches'] as $x) $m .= '<div>' . RULES[$x['rule']] . ': ' . pqty($x['qty']) . ($x['rule'] === 'missing' ? ', counted at £0' : ' cost ' . pgbp($x['cost'])) . ($x['rule'] === '30-day' ? ', bought ' . dmy($x['date']) : '') . '</div>';
            $h .= '<tr><td class="nw">' . dmy($d['day']) . '</td><td>' . e($d['asset']) . (SelfAssessment::estimated($d, $notes) ? '<div class="small"><b>Estimated</b></div>' : '') . '</td><td class="n">' . pqty($d['qty']) . '</td><td class="n">' . pgbp($d['proceeds']) . '</td><td class="n">' . pgbp($d['cost']) . '</td><td class="n">' . pgbp($d['fees']) . '</td><td class="n">' . pgbp($d['gain']) . "</td><td class=\"small\">$m</td></tr>";
        }
        $h .= '</tbody><tfoot><tr><td colspan="3">' . plural($s['count'], 'disposal', 'disposals') . '</td><td class="n">' . pgbp($s['proceeds']) . '</td><td class="n" colspan="2">' . pgbp($s['costs']) . '</td><td class="n">' . pgbp($s['net']) . '</td><td class="small">Gains ' . pgbp($s['gains']) . ', losses ' . pgbp($s['losses']) . '</td></tr></tfoot></table></div>';
    }
    $h .= '<h3>Income</h3>';
    if (!$inc) $h .= '<p class="muted">No rewards or other income recorded in this tax year.</p>';
    else {
        usort($inc, function ($a, $c) { return strcmp($a['day'], $c['day']); }); $sum = [];
        $h .= '<div class="tw"><table class="work"><thead><tr><th>Date received</th><th>Coin</th><th>From</th><th class="n">Quantity</th><th class="n">Value when received</th></tr></thead><tbody>';
        foreach ($inc as $x) {
            $from = $txs[$x['txId']]['wallet'] ?? ''; $many = preg_match('/monthly total of \d+/i', (string)($notes[$x['txId']] ?? ''), $mm) ? ', ' . strtolower($mm[0]) : ''; $sum[$from . "\n" . $x['asset']] = ($sum[$from . "\n" . $x['asset']] ?? 0.0) + $x['value'];
            $h .= '<tr><td class="nw">' . dmy($x['day']) . '</td><td>' . e($x['asset']) . '</td><td>' . e($from) . e($many) . '</td><td class="n">' . pqty($x['qty']) . '</td><td class="n">' . pgbp($x['value']) . '</td></tr>';
        }
        $by = []; foreach ($sum as $k => $v) { [$from, $a] = explode("\n", $k); $by[] = e(trim("$from $a")) . ' ' . pgbp($v); }
        $h .= '</tbody><tfoot><tr><td colspan="4">' . plural(count($inc), 'payment', 'payments') . '<div class="small">' . implode(', ', $by) . '</div></td><td class="n">' . pgbp($s['income']) . '</td></tr></tfoot></table></div>';
    }
    $h .= '</section>';

    // ---- where the boxes and rules come from
    $src = []; if ($form) foreach ($form['docs'] as $l => $u) $src[$l . " $ends"] = SelfAssessment::PUB . $u;
    $li = ''; foreach ($src + SelfAssessment::GUIDES as $l => $u) $li .= '<li><a href="' . e($u) . '" target="_blank" rel="noopener noreferrer">' . $l . '</a></li>';
    return $h . '<section class="card guide"><div class="card-head"><h2>HMRC sources</h2></div><ul class="sources">' . $li . '</ul></section><p class="foot guide">A guide to help you fill in your own return, not tax advice. Boxes were checked against HMRC\'s forms on 29 December 2026.</p>';
}
