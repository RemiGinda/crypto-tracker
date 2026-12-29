<?php
const PAGES = ['overview' => 'Overview', 'transactions' => 'Transactions', 'staking' => 'Staking rewards', 'tax' => 'Tax', 'import' => 'Import', 'settings' => 'Settings'];

/** One line icon, drawn in the button's own colour. */
function icon(string $class, string $shapes): string
{
    return '<svg class="' . $class . '" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $shapes . '</svg>';
}

/** The private mode switch. The page always holds the figures, and html[data-private] in style.css hides them, so nothing masked can reach a form or the records. */
function eye(App $app, bool $reveal = false): string
{
    $on = !$reveal && $app->store->get('private', false);
    return act('private', icon('open', '<path d="M2 12c2.6-4.4 6-6.6 10-6.6s7.4 2.2 10 6.6c-2.6 4.4-6 6.6-10 6.6S4.6 16.4 2 12z"/><circle cx="12" cy="12" r="3"/>') . icon('shut', '<path d="M2 9c2.6 4.4 6 6.6 10 6.6S19.4 13.4 22 9M4.9 12.7l-2.4 2.8M9.3 15.2l-1 3.8M14.7 15.2l1 3.8M19.1 12.7l2.4 2.8"/>'),
        'eye', ['on' => $on ? '0' : '1', 'back' => http_build_query(array_filter($_GET, 'is_string'))], 'aria-label="Private mode, hides amounts" aria-pressed="' . ($on ? 'true' : 'false') . '" title="' . ($on ? 'Show amounts' : 'Hide amounts') . '"');
}

/** Update prices. While it runs, when it's done and when it fails, app.js changes the icon and the tooltip. */
function prices_button(): string
{
    return '<button class="ico" id="prices" data-sync="history,live,chart" aria-label="Update prices" title="Update prices">'
        . icon('go', '<path d="M20 11a8 8 0 0 0-14.3-4L3.5 9.5M3.5 4.5v5h5M4 13a8 8 0 0 0 14.3 4l2.2-2.5M20.5 19.5v-5h-5"/>') . icon('ok', '<path d="M4.5 12.5l5 5L19.5 7"/>') . '</button>';
}

/** The theme switch shows what a press gives: a sun in the dark theme, a moon in the light one. */
function theme_button(string $theme): string
{
    $to = $theme === 'dark' ? 'light' : 'dark';
    $svg = $to === 'light' ? icon('sun', '<circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M2.5 12h2M19.5 12h2M5.3 5.3l1.4 1.4M17.3 17.3l1.4 1.4M5.3 18.7l1.4-1.4M17.3 6.7l1.4-1.4"/>') : icon('moon', '<path d="M20.5 14.2A8.6 8.6 0 0 1 9.8 3.5a8.6 8.6 0 1 0 10.7 10.7z"/>');
    return act('theme', $svg, 'ico', ['back' => http_build_query(array_filter($_GET, 'is_string'))], "aria-label=\"Switch to $to theme\" title=\"Switch to $to theme\"");
}

/** $reveal shows this one page in full even in private mode, after the visitor asked for it. */
function page(string $page, string $body, ?App $app = null, bool $reveal = false): string
{
    $theme = $app ? $app->store->get('theme', 'dark') : 'dark';
    $nav = $tools = $top = $end = ''; $auto = '';
    if ($app) {
        foreach (PAGES as $k => $l) $nav .= '<a href="' . e($k === 'overview' ? 'index.php' : url(['page' => $k])) . '"' . ($k === $page || (($page === 'edit' || $page === 'activity') && $k === 'transactions') || ($page === 'wallet' && $k === 'staking') || ($page === 'report' && $k === 'tax') ? ' aria-current="page"' : '') . ">$l</a>";
        // On the overview the eye is beside the portfolio value, except when there isn't one yet.
        $tools = ($page === 'overview' ? '' : eye($app, $reveal)) . prices_button() . theme_button($theme);
        if ($app->demo) $top = '<div class="notice"><span><b>Sample data.</b> These transactions and prices are made up. Nothing here is saved.</span>' . act('undemo', 'Use my own data') . '</div>';
        else {
            $changed = $app->store->get('changedAt', 0); $backup = $app->store->get('backupAt', 0);
            if ($bad = $app->backup->problem($app->store)) $top = '<div class="notice"><span><b>Backups need attention.</b> ' . e($bad) . '</span>' . act('backup', 'Download backup') . '</div>';
            // With automatic backups on, this runs on a server, and the download is the only copy anywhere else.
            $server = $app->backup->on();
            if ($page === 'overview' && $app->txs && $changed > $backup && time() - $backup > ($server ? 1 : 7) * 86400) $end = '<div class="notice"><span>' . ($server ? 'You have changes that aren\'t in a downloaded backup yet. If the server is lost, so are its own backups.' : 'You have changes that aren\'t backed up.') . '</span>' . act('backup', 'Download backup') . '</div>';
            // Live prices are fetched on every page (see tick in app.js). This is the slower check for missing past prices.
            $stale = $app->r['holdings'] && time() - $app->store->get('historyAt', 0) > 600;
            if ($page !== 'import' && $page !== 'edit' && $page !== 'report' && ($stale || !empty($_SESSION['auto']))) { $auto = ' data-auto="history' . ($page === 'overview' ? ',days' : '') . '"'; unset($_SESSION['auto']); }
            $auto .= ' data-live' . ($page === 'overview' ? '="page"' : '');
        }
    }
    $flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
    $toast = $flash ? '<span>' . e($flash['msg']) . '</span>' . ($flash['undo'] ? act('undo', 'Undo', 'link') : '') : '';
    $v = max(@filemtime(dirname(__DIR__) . '/assets/app.js'), @filemtime(dirname(__DIR__) . '/assets/style.css'));
    $icon = 'assets/icon.svg?v=' . @filemtime(dirname(__DIR__) . '/assets/icon.svg');
    return '<!DOCTYPE html><html lang="en-GB" data-theme="' . $theme . '"' . ($app && $app->store->get('private', false) ? ($reveal ? ' data-reveal' : ' data-private') : '') . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e(PAGES[$page] ?? ($page === 'wallet' ? 'Staking wallet' : ($page === 'activity' ? 'New transactions' : ($page === 'report' ? 'Self Assessment guide' : 'Portfolio')))) . ' · Crypto Tracker</title>'
        . '<link rel="icon" type="image/svg+xml" href="' . $icon . '"><link rel="stylesheet" href="assets/style.css?v=' . $v . '"><script src="assets/app.js?v=' . $v . '" defer></script></head>'
        . '<body data-csrf="' . e($_SESSION['csrf'] ?? '') . '"' . $auto . '><header><h1><img src="' . $icon . '" alt="">Crypto Tracker</h1><nav aria-label="Sections">' . $nav . '</nav>' . ($app ? view_ticker($app) : '') . '<div class="tools">' . $tools . '</div></header>'
        . "<main>$top$body$end</main>" . '<div id="toast" role="status"' . ($toast ? ' class="on"' : '') . ">$toast</div></body></html>";
}

/** BTC, ETH and CRO in the header, in every currency, with the switch for the whole overview. Pounds are the same stored prices as Holdings. Says so when a price isn't current. */
function view_ticker(App $app): string
{
    $h = ''; $late = $app->demo ? [] : $app->store->get('liveLate', []); $rates = $app->rates(); $uk = new DateTimeZone('Europe/London');
    foreach (Prices::HEADER as $a) {
        $p = $app->live[$a] ?? null;
        if (!$p && $app->demo) continue;
        $at = (int)($late[$a] ?? $app->liveAt); $old = !$p || time() - $at > 120; $t = $at ? (new DateTime('@' . $at))->setTimezone($uk) : null;
        $when = $p && $t ? $t->format($t->format('Y-m-d') === App::today() ? '\a\t H:i' : 'j M') : '';
        $h .= '<div' . ($old ? ' class="old"' : '') . ' title="' . ($old ? ($p ? 'Not the latest price' : 'No price yet') : '24 hour change') . '">' . coin_icon($a) . '<span class="sym">' . e($a) . '</span>';
        foreach (Currency::ALL as $c => $_) {
            if ($c !== 'gbp' && !isset($rates[$c])) continue;
            $ch = $app->change($a, $c);
            $h .= "<b class=\"$c\">" . (new Currency($c, (float)($rates[$c]['rate'] ?? 1)))->price($p['gbp'] ?? null) . '</b>' . ($old ? "<span class=\"ch $c\">$when</span>" : "<span class=\"ch $c " . tone($ch) . '">' . pct($ch) . '</span>');
        }
        $h .= '</div>';
    }
    // The sample data has no exchange rates, so it has no switch either.
    $ccy = $app->currency()->code; $sw = '';
    if (!$app->demo) foreach (Currency::ALL as $c => [$sign, $name]) {
        $can = $c === 'gbp' || isset($rates[$c]);
        $sw .= "<button type=\"button\" data-ccy=\"$c\" aria-pressed=\"" . ($c === $ccy ? 'true' : 'false') . "\" aria-label=\"$name\" title=\"" . ($can ? "Show the overview and these prices in $name" : 'No exchange rate yet. Press Update prices') . '"' . ($can ? '' : ' disabled') . ">$sign</button>";
    }
    return "<div class=\"ticker\" data-ccy=\"$ccy\" role=\"group\" aria-label=\"Live prices\"><div class=\"coins\">$h</div>" . ($sw ? "<span class=\"ccy\" role=\"group\" aria-label=\"Currency\">$sw</span>" : '') . '</div>';
}

/** Which rate the overview is using, and what it doesn't touch. Nothing to say in pounds. */
function view_rate(App $app, Currency $m): string
{
    if ($m->code === 'gbp') return '';
    $at = (int)($app->rates()[$m->code]['at'] ?? 0); $one = $m->code === 'usd' ? '$' . number_format($m->rate, 4) : number_format($m->rate, 4) . "\u{a0}zł";
    return '<p class="foot">Shown in ' . Currency::ALL[$m->code][1] . " at £1 = $one (CoinGecko, " . ago($at) . (time() - $at > 86400 ? ', <b>not the latest rate</b>' : '') . '). Your records and tax figures stay in pounds.</p>';
}

function view_attention(App $app): string
{
    $li = []; $by = [];
    // Shortfalls accepted as they are, saved as "coin|day" => amount. If the amount changes, the warning comes back.
    $accepted = $app->store->get('acceptedShortfalls', []);
    foreach ($app->r['issues'] as $i) if (abs(($accepted[$i['asset'] . '|' . $i['day']] ?? 0) - $i['qty']) > 1e-6) $by[$i['asset']][] = $i;
    foreach ($by as $a => $l) $li[] = ['<b>' . e($a) . ': sold more than you\'ve recorded buying.</b> ' . pqty(array_sum(array_column($l, 'qty'))) . ' ' . e($a) . ' is counted at zero cost, so the gain is probably too high. A wallet or exchange is likely missing.', 'issue:' . $a, ''];
    if ($n = count($app->r['needs'])) $li[] = ['<b>' . plural($n, 'value is', 'values are') . ' missing a price</b> and counted as £0 until filled in.', 'needs', '<button class="link" data-sync="history">Look up</button>'];
    if ($n = count($app->r['transferIssues'])) $li[] = ['<b>' . plural($n, 'transfer has', 'transfers have') . ' no matching other side.</b> Check these were moves between your own wallets, not payments or gifts.', 'transfers', ''];
    if (!$app->demo) foreach ($app->wallets() as $w) {
        $i = $w->info(); $go = url(['page' => 'wallet']); $which = count($app->wallets()) > 1 || $w->named() ? e($w->name()) : 'your staking wallet';
        if ($i['address'] === '') continue;
        if ($n = $w->count('ask') + $w->count('new')) $li[] = ['<b>' . plural($n, 'payment', 'payments') . ' to ' . $which . ' ' . ($n === 1 ? 'is' : 'are') . ' waiting for you.</b> Not counted until you\'ve had a look.', $go, ''];
        if ($i['errorSince'] && time() - $i['errorSince'] > 2 * 86400) $li[] = ['<b>' . ($which === 'your staking wallet' ? 'Your staking wallet' : $which) . ' hasn\'t synced for ' . plural((int)((time() - $i['errorSince']) / 86400), 'day', 'days') . '.</b> ' . e($i['error']), $go, ''];
    }
    if (!$app->demo) {
        $go = url(['page' => 'activity']); $i = $app->activity()->state();
        if ($n = $app->activity()->count('ask')) $li[] = ['<b>' . plural($n, 'new transaction needs', 'new transactions need') . ' an answer from you.</b> Not counted until you say what ' . ($n === 1 ? 'it was.' : 'they were.'), $go, ''];
        if ($i['errorSince'] && time() - $i['errorSince'] > 2 * 86400) $li[] = ['<b>Your wallets haven\'t been checked for new transactions for ' . plural((int)((time() - $i['errorSince']) / 86400), 'day', 'days') . '.</b> ' . e($i['error']), $go, ''];
    }
    if (!$li) return '';
    $h = '';
    foreach ($li as $l) $h .= "<li><span>$l[0]</span><span class=\"row\" style=\"flex-wrap:nowrap\">$l[2]<a href=\"" . e(strpos($l[1], 'index.php') === 0 ? $l[1] : url(['page' => 'transactions', 'look' => $l[1]])) . '">Show</a></span></li>';
    return '<section class="card"><div class="card-head"><h2><span class="warnmark" aria-hidden="true">!</span>Needs a look before you trust the numbers</h2></div><ul class="todo">' . $h . '</ul></section>';
}

/** Value, cost and money in or out for every day. app.js draws the part that's picked on the strip underneath. */
function view_chart(App $app, Currency $m): string
{
    $now = App::today(); $tls = $app->r['timeline'];
    if (!$tls) return '';
    $first = min(array_map(function ($t) { return $t[0]['day']; }, $tls)); $span = (int)round((strtotime($now) - strtotime($first)) / 86400);
    if ($span < 14) return '';
    $V = $C = $F = $U = $gaps = []; $held = $priced = 0; $at = array_fill_keys(array_keys($tls), -1); $flows = $app->flows();
    $peak = array_map(function ($t) { return max(array_column($t, 'qty')); }, $tls);
    for ($off = 0; $off <= $span; $off++) {
        $d = Engine::addDays($first, $off); $v = $c = $u = 0.0;
        foreach ($tls as $a => $t) {
            while (isset($t[$at[$a] + 1]) && $t[$at[$a] + 1]['day'] <= $d) $at[$a]++;
            $s = $at[$a] >= 0 ? $t[$at[$a]] : null;
            if (!$s || !($s['qty'] > 0)) continue;
            $p = ($d === $now && isset($app->live[$a])) ? $app->live[$a]['gbp'] : $app->chartPriceOn((string)$a, $d, 7);
            // Rounding dust left after selling everything is worth nothing, so don't report it as missing.
            if ($p === null && $s['qty'] < $peak[$a] * 1e-6) continue;
            $held++;
            if ($p === null) { $gaps[$a] = 1; $u += $s['cost']; continue; }
            $priced++; $v += $p * $s['qty']; $c += $s['cost'];
        }
        $V[] = round($v * $m->rate, 2); $C[] = round($c * $m->rate, 2);
        if (isset($flows[$d])) $F[] = [$off, round($flows[$d] * $m->rate, 2)];
        // Coins without a price that day are counted at cost in the performance figure, so a gap doesn't look like a loss.
        if ($u > 0) $U[] = [$off, round($u * $m->rate, 2)];
    }
    $head = '<section class="card"><div class="card-head"><h2>Value over time</h2>';
    if (!$held || $priced / $held < 0.5) return $head . '<button class="btn" data-sync="chart">Load price history</button></div><p class="muted">Draws your portfolio\'s value against what you paid. It needs daily prices for each coin, so it takes a little while the first time.</p></section>';
    $quick = '';
    foreach (['1M' => 'Last month', '3M' => 'Last 3 months', '1Y' => 'Last year', 'All' => 'Everything'] as $k => $l) $quick .= "<button type=\"button\" data-span=\"$k\" aria-pressed=\"false\" aria-label=\"$l\" title=\"$l\">$k</button>";
    $grip = function (string $k, string $l) { return "<div class=\"grip $k\" data-grip=\"$k\" role=\"slider\" tabindex=\"0\" aria-label=\"$l\"><i></i></div>"; };
    return $head . '<div class="legend"><span>Value</span><span class="c">What you paid for it<em id="off"></em></span></div></div>'
        . '<div class="period"><div class="spans noprint" role="group" aria-label="Period">' . $quick . '</div><span id="dates" class="muted"></span></div><dl id="perf"></dl>'
        . '<div class="chart" id="chart" data-ccy="' . $m->code . '" data-days="' . e(json_encode(['from' => $first, 'v' => $V, 'c' => $C, 'f' => $F, 'u' => $U])) . '"></div>'
        . '<div class="strip noprint" id="strip" role="group" aria-label="Pick a period"><svg preserveAspectRatio="none" aria-hidden="true"></svg><div class="win"></div>' . $grip('a', 'Start of the period') . $grip('b', 'End of the period') . '</div>'
        . '<p class="small muted noprint striphint">Drag across the strip to zoom in on a period, or drag its handles.</p>'
        . '<p class="small muted perfnote">Performance is how much the value changed, leaving out money you added or took out. It includes rewards.</p>'
        . ($m->code === 'gbp' ? '' : '<p class="small muted" style="margin-top:10px">Past values are in pounds on the day, all converted at the rate above, so the line shows your coins moving and not the exchange rate.</p>')
        . ($gaps ? '<p class="small muted" style="margin-top:10px">Left out where no price was found: ' . e(implode(', ', array_keys($gaps))) . '. <button class="link" data-sync="chart">Load missing prices</button></p>' : '') . '</section>';
}

function coin_icon(string $asset): string
{
    $f = 'assets/coins/' . strtolower($asset) . '.svg';
    if (preg_match('/^[a-z0-9]+$/i', $asset) && is_file(dirname(__DIR__) . '/' . $f)) return '<img class="coin" src="' . $f . '" alt="" width="24" height="24">';
    return '<span class="coin" aria-hidden="true">' . e(clip($asset, 1)) . '</span>';
}

/** The five biggest coins as a share of the total, with everything else as Others. Expects rows sorted by value. */
function view_top(array $rows, float $total, Currency $m): string
{
    $rows = array_values(array_filter($rows, function ($r) { return $r['value'] > 0; }));
    if (!$rows || $total <= 0) return '';
    $top = array_slice($rows, 0, 5); $rest = array_slice($rows, 5);
    if (count($rest) === 1) { $top[] = $rest[0]; $rest = []; }
    if ($rest) {
        // Combined 24h change: what these are worth now against what they were worth a day ago.
        $now = $was = 0.0;
        foreach ($rest as $r) if ($r['ch'] !== null && $r['ch'] > -100) { $now += $r['value']; $was += $r['value'] / (1 + $r['ch'] / 100); }
        $top[] = ['asset' => null, 'value' => array_sum(array_column($rest, 'value')), 'ch' => $was > 0 ? ($now / $was - 1) * 100 : null, 'names' => implode(', ', array_column($rest, 'asset'))];
    }
    $bar = $list = '';
    foreach ($top as $i => $r) {
        $share = $r['value'] / $total * 100; $pc = $share < 0.1 ? '&lt;0.1%' : number_format($share, 1) . '%'; $c = $r['asset'] === null || $i > 4 ? 'cx' : 'c' . ($i + 1);
        $name = $r['asset'] === null ? 'Others' : e($r['asset']);
        $bar .= '<i class="' . $c . '" style="flex-grow:' . sprintf('%.4F', $share) . '" title="' . $name . ' ' . $pc . '"></i>';
        $list .= '<tr><td><span class="who"><i class="dot ' . $c . '"></i>' . ($r['asset'] === null ? '<span class="muted" title="' . e($r['names']) . '">Others</span>' : coin_icon($r['asset']) . '<b>' . $name . '</b>') . '</span></td><td class="n ' . tone($r['ch']) . '">' . pct($r['ch']) . '</td><td class="n">' . pv($m->money($r['value'])) . '</td><td class="n"><b>' . $pc . '</b></td></tr>';
    }
    return '<section class="card top"><div class="card-head"><h2>Top holdings</h2></div><div class="split" aria-hidden="true">' . $bar . '</div>'
        . '<table><thead><tr><th>Coin</th><th class="n">24h</th><th class="n">Value</th><th class="n">Share</th></tr></thead><tbody>' . $list . '</tbody></table></section>';
}

function view_overview(App $app): string
{
    if (!$app->txs) return '<section class="card empty"><h2>Start with your transactions</h2><p>Import the CSV export from each exchange and wallet you use. Everything is stored on this computer.</p><div class="row"><a class="btn primary" href="' . e(url(['page' => 'import'])) . '">Import a CSV</a><a class="btn" href="' . e(url(['page' => 'edit'])) . '">Add one by hand</a>' . act('demo', 'Look around with sample data') . '</div><p class="small">Used the earlier single-file version? Download a backup there, then <a href="' . e(url(['page' => 'settings'])) . '">restore it here</a>.</p></section>';
    $rows = []; $total = $cost = 0.0; $none = []; $m = $app->currency();
    foreach ($app->r['holdings'] as $h) {
        $p = $app->live[$h['asset']] ?? null; $h['price'] = $p['gbp'] ?? null; $h['ch'] = $p ? $app->change((string)$h['asset'], $m->code) : null; $h['value'] = $p ? $p['gbp'] * $h['qty'] : null;
        if ($p) { $total += $h['value']; $cost += $h['cost']; } else $none[] = $h['asset'];
        $rows[] = $h;
    }
    usort($rows, function ($a, $b) { return ($b['value'] ?? -1) <=> ($a['value'] ?? -1); });
    $y = Engine::taxYear(App::today()); $s = Engine::yearSummary($app->r, $y, $app->band()); $un = $total - $cost;
    $when = $app->liveAt ? 'Prices from ' . (new DateTime('@' . $app->liveAt))->setTimezone(new DateTimeZone('Europe/London'))->format('j M, H:i') : 'Prices not loaded yet';
    $h = '<section class="kpis"><div><div class="l">Portfolio value' . eye($app) . '</div><div class="v">' . ($rows && count($none) === count($rows) ? '–' : pv($m->money($total))) . "</div><div class=\"s\">$when</div></div>"
        . '<div><div class="l">Unrealised gain</div><div class="v ' . tone($un) . '">' . pv($m->signed($un)) . '</div><div class="s keep">' . ($cost ? pv(pct($un / $cost * 100) . ' on ' . $m->money($cost, 0) . ' cost') : '') . '</div></div>'
        . '<div><div class="l">Realised in ' . Engine::taxYearLabel($y) . '</div><div class="v ' . tone($s['net']) . '">' . psigned($s['net']) . '</div><div class="s">' . plural($s['count'], 'disposal', 'disposals') . ($m->code === 'gbp' ? '' : ', in pounds for tax') . '</div></div>'
        . '<div><div class="l">Tax-free allowance left</div><div class="v">' . pgbp($s['allowanceLeft'], 0) . '</div><div class="s">of ' . gbp($s['aea'], 0) . ', resets 6 April</div></div></section>'
        . view_rate($app, $m) . view_attention($app) . view_chart($app, $m) . view_top($rows, $total, $m) . '<section class="card"><div class="card-head"><h2>Holdings</h2>' . ($none && $app->liveAt ? '<a href="' . e(url(['page' => 'settings'])) . '">No price for ' . e(implode(', ', $none)) . '. Choose the right coin</a>' : '') . '</div>';
    if (!$rows) $h .= '<p class="muted">You don\'t hold any coins right now.</p>';
    else {
        $h .= '<div class="tw"><table><thead><tr><th>Coin</th><th class="n">Amount</th><th class="n">Price</th><th class="n">24h</th><th class="n">Average cost</th><th class="n">Value</th><th class="n">Gain</th><th class="n">Share</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $gain = $r['value'] === null ? null : $r['value'] - $r['cost']; $share = $r['value'] !== null && $total ? $r['value'] / $total * 100 : null;
            $h .= '<tr><td><b>' . e($r['asset']) . '</b></td><td class="n">' . pqty($r['qty']) . '</td><td class="n">' . $m->price($r['price']) . '</td><td class="n ' . tone($r['ch']) . '">' . pct($r['ch']) . '</td><td class="n">' . $m->price($r['cost'] / $r['qty']) . '</td><td class="n">' . pv($m->money($r['value'])) . '</td><td class="n ' . tone($gain) . '">'
                . ($gain === null ? '–' : pv($m->signed($gain)) . '<div class="small">' . ($r['cost'] ? pv(pct($gain / $r['cost'] * 100)) : '') . '</div>') . '</td><td class="n">' . ($share === null ? '–' : '<div class="share"><span class="track"><i style="width:' . sprintf('%.1F', max(2, $share)) . '%"></i></span><span>' . number_format($share, 1) . '%</span></div>') . '</td></tr>';
        }
        $h .= '</tbody></table></div>';
    }
    foreach ($app->r['unclaimed'] as $u) $h .= '<p class="small muted" style="margin-top:12px">Left out: ' . pqty($u['qty']) . ' ' . e($u['asset']) . ' you lost, which cost ' . pgbp($u['cost']) . '. No tax loss is counted until you claim it.</p>';
    return $h . '</section><p class="foot">Price data by <a href="https://www.coingecko.com" target="_blank" rel="noopener noreferrer">CoinGecko</a>. Past daily prices from Coinbase Exchange, with <a href="https://defillama.com" target="_blank" rel="noopener noreferrer">DefiLlama</a> filling gaps in the chart.</p>';
}

function view_transactions(App $app, array $g): string
{
    $get = function ($k) use ($g) { return is_string($g[$k] ?? null) ? $g[$k] : ''; };
    $q = trim($get('q')); $type = $get('type'); $look = $get('look'); $n = max(100, (int)$get('n')); $need = array_flip(array_column($app->r['needs'], 'txId')); $ids = null;
    if ($look === 'needs') $ids = $need;
    elseif ($look === 'transfers') $ids = array_flip(array_column($app->r['transferIssues'], 'id'));
    elseif (strpos($look, 'issue:') === 0) { $ids = []; foreach ($app->r['issues'] as $i) if ('issue:' . $i['asset'] === $look) $ids += array_flip($i['txIds']); }
    $list = array_reverse(array_values(array_filter($app->txs, function ($t) use ($q, $type, $ids) {
        return ($ids === null || isset($ids[$t['id']])) && ($type === '' || $t['type'] === $type) && ($q === '' || stripos(implode(' ', [$t['inAsset'] ?? '', $t['outAsset'] ?? '', $t['feeAsset'] ?? '', $t['wallet'] ?? '', $t['note'] ?? '', substr($t['date'], 0, 10)]), $q) !== false);
    })));
    if ($app->demo) usort($list, function ($a, $b) { return strcmp($b['date'], $a['date']); });
    $h = '<section class="card"><div class="card-head"><form class="row" method="get" action="index.php"><input type="hidden" name="page" value="transactions"><input type="search" name="q" placeholder="Search coin, wallet, note" aria-label="Search transactions" value="' . e($q) . '">' . select('type', ['' => 'All types'] + TYPES, $type, 'aria-label="Filter by type" data-submit') . '<button class="btn">Search</button></form><div class="row"><form method="post" action="index.php" enctype="multipart/form-data" class="inline">' . csrf() . '<input type="hidden" name="do" value="upload"><input type="hidden" name="from" value="cryptocom"><label class="btn pick" title="Token Wallet or Cash Wallet export from the Crypto.com App. You see what will be added before anything is saved.">Import Crypto.com CSV<input type="file" name="file" accept=".csv,text/csv" data-upload></label><noscript><button class="btn">Go</button></noscript></form><form method="post" action="index.php" enctype="multipart/form-data" class="inline">' . csrf() . '<input type="hidden" name="do" value="upload"><input type="hidden" name="from" value="coinbase"><label class="btn pick" title="Statement from Coinbase, downloaded as a CSV. You see what will be added before anything is saved.">Import Coinbase CSV<input type="file" name="file" accept=".csv,text/csv" data-upload></label><noscript><button class="btn">Go</button></noscript></form><a class="btn" href="' . e(url(['page' => 'export-tx'])) . '">Export CSV</a><a class="btn primary" href="' . e(url(['page' => 'edit'])) . '">Add transaction</a></div></div>'
        . '<p class="small muted" style="margin-bottom:8px">' . plural(count($list), 'transaction', 'transactions') . ($ids !== null ? ' that need a look. <a href="' . e(url(['page' => 'transactions'])) . '">Show all</a>' : '') . ($app->demo ? '' : ' · <a href="' . e(url(['page' => 'activity'])) . '">New from your wallets' . (($w = $app->activity()->count('ask')) ? ' (' . $w . ')' : '') . '</a>') . '</p>';
    if (!$list) return $h . '<p class="muted">Nothing matches.</p></section>';
    $h .= '<div class="tw"><table><thead><tr><th>Date</th><th>Type</th><th class="n">Out</th><th class="n">In</th><th class="n">Fee</th><th class="n">Value</th><th>Wallet</th><th></th></tr></thead><tbody>';
    foreach (array_slice($list, 0, $n) as $t) {
        $v = Engine::valueOf($t, [$app, 'priceOn']); $note = $t['note'] ?? '';
        $h .= '<tr><td class="nw">' . dmy(Engine::ukDay($t['date'])) . '</td><td>' . (TYPES[$t['type']] ?? '') . ($note !== '' ? '<div class="small muted">' . hush(clip($note, 70)) . '</div>' : '') . '</td><td class="n">' . pamount($t['outQty'] ?? null, $t['outAsset'] ?? null) . '</td><td class="n">' . pamount($t['inQty'] ?? null, $t['inAsset'] ?? null) . '</td><td class="n">' . pamount($t['feeQty'] ?? null, $t['feeAsset'] ?? null) . '</td><td class="n">'
            . (isset($need[$t['id']]) ? '<span class="warnmark">!</span>No price' : ($t['type'] === 'transfer' || $v === null ? '' : pgbp($v))) . '</td><td>' . e($t['wallet'] ?? '') . '</td><td class="n"><a href="' . e(url(['page' => 'edit', 'id' => $t['id']])) . '">Edit</a></td></tr>';
    }
    $h .= '</tbody></table></div>';
    if (count($list) > $n) $h .= '<p style="margin-top:14px"><a class="btn" href="' . e(url(array_filter(['page' => 'transactions', 'q' => $q, 'type' => $type, 'look' => $look, 'n' => $n + 200]))) . '">Show more</a></p>';
    return $h . '</section>';
}

function view_edit(App $app, array $g): string
{
    $id = is_string($g['id'] ?? null) ? $g['id'] : ''; $old = null;
    foreach ($app->demo ? $app->txs : $app->store->txs() as $t) if ($t['id'] === $id) $old = $t;
    if ($id !== '' && !$old) return '<section class="card"><p>That transaction no longer exists.</p></section>';
    $t = $old ?: ['type' => 'trade', 'date' => gmdate('Y-m-d\TH:i'), 'outAsset' => 'GBP'];
    $form = $_SESSION['form'] ?? null; unset($_SESSION['form']);
    if ($form && ($form['post']['id'] ?? '') === $id) $t = $form['post'] + ['reviewed' => null];
    $f = function ($k, $l, $x = '') use ($t) {
        $v = $t[$k] ?? ''; if (is_float($v)) $v = rtrim(rtrim(sprintf('%.12F', $v), '0'), '.');
        $x .= in_array($k, ['outQty', 'inQty', 'feeQty', 'valueGbp', 'feeGbp'], true) || ($k === 'note' && preg_match('/\d/', $v)) ? ' class="pvi"' : '';
        return "<label class=\"f\">$l<input name=\"$k\" value=\"" . e($k === 'date' ? substr($v, 0, 16) : $v) . "\" $x></label>";
    };
    $num = 'inputmode="decimal" autocomplete="off"'; $ph = ' placeholder="Looked up for you"';
    return '<section class="card narrow"><div class="card-head"><h2>' . ($old ? 'Edit transaction' : 'Add transaction') . '</h2></div>' . ($form ? '<p class="bad" role="alert" style="margin-bottom:14px">' . e($form['err']) . '</p>' : '')
        . '<form method="post" action="index.php" class="stack">' . csrf() . '<input type="hidden" name="do" value="save-tx"><input type="hidden" name="id" value="' . e($id) . '">'
        . '<div class="grid pairs"><label class="f">Type' . select('type', TYPES, $t['type']) . '</label>' . $f('date', 'Date and time (UTC)', 'type="datetime-local" required') . '</div>'
        . '<div class="grid pairs">' . $f('outQty', 'You gave', $num) . $f('outAsset', 'Coin or currency', 'placeholder="GBP"') . $f('inQty', 'You got', $num) . $f('inAsset', 'Coin or currency', 'placeholder="BTC"') . '</div>'
        . '<div class="grid pairs">' . $f('feeQty', 'Fee', $num) . $f('feeAsset', 'Fee coin or currency', 'placeholder="GBP"') . $f('valueGbp', 'Value in GBP (coin to coin)', $num . $ph) . $f('feeGbp', 'Fee in GBP (paid in a coin)', $num . $ph) . '</div>'
        . '<div class="grid pairs">' . $f('wallet', 'Wallet or exchange') . $f('note', 'Note') . '</div>'
        . ($old && $old['type'] === 'transfer' ? '<label class="row small"><input type="checkbox" name="reviewed" value="1"' . (!empty($t['reviewed']) ? ' checked' : '') . '> I\'ve checked this was between my own wallets</label>' : '')
        . '<div class="actions"><a class="btn" href="' . e(url(['page' => 'transactions'])) . '">Cancel</a><button class="btn primary">Save</button></div></form>' . ($old ? '<div class="under">' . act('delete', 'Delete', 'btn danger', ['id' => $id]) . '</div>' : '') . '</section>';
}

/** Advice on whether the year needs reporting. Reads the summary and changes no figures. */
function view_report(App $app, array $s, bool $current): string
{
    $label = Engine::taxYearLabel($s['year']); $far = $current ? ' so far' : ''; $over = $near = [];
    // A year just under a limit (within 10%) still deserves a second look.
    foreach ([['Gains before losses', $s['gains'], $s['aea'], 'allowance'], ['Total sales', $s['proceeds'], $s['reportLimit'], 'sales limit, which applies if you file Self Assessment']] as [$name, $v, $max, $what]) {
        if ($v > $max) $over[] = "<li><span>$name" . ($far ?: '') . ': <b>' . pgbp($v) . '</b>, over the ' . gbp($max, 0) . " $what.</span></li>";
        elseif ($v > $max * 0.9) $near[] = "<li><span>$name" . ($far ?: '') . ': <b>' . pgbp($v) . '</b>, only ' . pgbp($max - $v) . ' under the ' . gbp($max, 0) . " $what.</span></li>";
    }
    $notes = array_column($app->txs, 'note', 'id');
    $est = count(array_filter($s['disposals'], function ($d) use ($notes) { return SelfAssessment::estimated($d, $notes); }));
    if (in_array($s['year'], $app->reportedYears(), true)) {
        return '<section class="report"><div class="row"><span>' . $label . ' is marked as reported to HMRC.</span>' . act('unreported', 'Undo', 'link noprint', ['year' => $s['year']]) . '</div>'
            . ($est ? '<p class="small muted">Part of these figures is estimated: ' . $est . ' of the ' . plural($s['count'], 'disposal', 'disposals') . ', marked in the transaction notes.</p>' : '') . '</section>';
    }
    if ($s['mustReport']) { $title = "Check this year: you probably need to report $label"; $text = $s['taxable'] > 0 ? 'There is probably tax to pay too, about ' . pgbp($s['tax']) . $far . '.' : 'There is probably no tax to pay' . $far . ', but HMRC can still want the year reported.'; }
    elseif ($near) { $title = "Check this year: $label is close to a reporting limit"; $text = 'Probably nothing to report' . $far . ', but a small correction could change that.'; }
    else { $title = "Probably nothing to report for $label$far"; $text = 'Gains before losses are ' . pgbp($s['gains']) . ' (limit ' . gbp($s['aea'], 0) . ') and total sales are ' . pgbp($s['proceeds']) . ' (limit ' . gbp($s['reportLimit'], 0) . ').'; }
    $h = '<section class="report' . ($over || $near ? ' check' : '') . "\"><h2>$title</h2><p>$text</p>" . ($over || $near ? '<ul class="todo">' . implode('', $over) . implode('', $near) . '</ul>' : '');
    if (!$over && $s['net'] < -0.004) $h .= '<p class="small muted">Losses were ' . pgbp(-$s['net']) . ' more than gains' . $far . '. They only count against other gains if you claim them with HMRC, by 5 April ' . ($s['year'] + 5) . '.</p>';
    if ($est) $h .= '<p class="small"><b>Part of these figures is estimated.</b> ' . $est . ' of the ' . plural($s['count'], 'disposal', 'disposals') . ' this year ' . ($est === 1 ? 'uses' : 'use') . ' an estimated amount, marked in the transaction notes.</p>';
    if (($over || $near) && !$app->demo) $h .= '<div class="noprint">' . act('reported', 'Mark as reported', 'btn', ['year' => $s['year']]) . '</div>';
    return $h . '</section>';
}

function view_tax(App $app, array $g): string
{
    $today = App::today(); $now = Engine::taxYear($today); $ys = [$now];
    foreach ($app->r['disposals'] as $d) $ys[] = $d['taxYear'];
    foreach ($app->r['income'] as $i) $ys[] = Engine::taxYear($i['day']);
    $ys = array_unique($ys); rsort($ys); $year = in_array((int)($g['year'] ?? $now), $ys, true) ? (int)($g['year'] ?? $now) : $now;
    $band = $app->band(); $s = Engine::yearSummary($app->r, $year, $band); $r = $s['rules']; $i = $band === 'basic' ? 0 : 1; $label = Engine::taxYearLabel($year);
    $opts = []; foreach ($ys as $y) $opts[$y] = 'Tax year ' . Engine::taxYearLabel($y);
    $inc = count(array_filter($app->r['income'], function ($x) use ($year) { return Engine::taxYear($x['day']) === $year; }));
    $recent = array_filter($app->r['disposals'], function ($d) use ($today) { return $d['day'] > Engine::addDays($today, -30); });
    $h = '<div class="row noprint" style="justify-content:space-between"><div class="row"><form method="get" action="index.php" class="inline"><input type="hidden" name="page" value="tax">' . select('year', $opts, $year, 'aria-label="Tax year" data-submit') . '<noscript><button class="btn">Go</button></noscript></form>'
        . '<form method="post" action="index.php" class="inline">' . csrf() . '<input type="hidden" name="do" value="band"><input type="hidden" name="year" value="' . $year . '">' . select('band', ['basic' => 'Lower rate', 'higher' => 'Higher rate'], $band, 'aria-label="Tax rate" data-submit') . '<noscript><button class="btn">Go</button></noscript></form></div><div class="row"><a class="btn primary" href="' . e(url(['page' => 'report', 'year' => $year])) . '">Self Assessment report</a><button class="btn" id="print">Print</button><a class="btn" href="' . e(url(['page' => 'export-tax', 'year' => $year])) . '">Export CSV</a></div></div>' . view_report($app, $s, $year === $now) . view_attention($app)
        . '<div class="two"><section class="card"><div class="card-head"><h2>Capital gains, ' . $label . '</h2></div><dl class="sum"><dt>Number of disposals</dt><dd>' . $s['count'] . '</dd>';
    foreach (['Disposal proceeds' => 'proceeds', 'Allowable costs' => 'costs', 'Gains' => 'gains', 'Losses' => 'losses'] as $l => $k) $h .= "<dt>$l</dt><dd>" . pgbp($s[$k]) . '</dd>';
    $h .= '<dt class="t">Net</dt><dd class="t ' . tone($s['net']) . '">' . psigned($s['net']) . '</dd><dt>Tax-free allowance</dt><dd>' . gbp($s['aea']) . '</dd><dt>Taxable</dt><dd>' . pgbp($s['taxable']) . '</dd><dt class="t">Estimated tax at ' . (isset($r['before']) ? $r['before']['rates'][$i] . '% / ' : '') . $r['rates'][$i] . '%</dt><dd class="t">' . pgbp($s['tax']) . '</dd></dl><p class="small muted" style="margin-top:14px">'
        . 'Leaves out losses from earlier years and gains on anything other than crypto.' . (!empty($r['unconfirmed']) ? ' <b>Rates for this year are not confirmed in this version.</b>' : '') . (isset($r['before']) ? ' Rates rose on 30 October 2024, so gains are split at that date.' : '') . '</p></section><div class="stack"><section class="card noprint"><div class="card-head"><h2>What if I sell?</h2></div>';
    $held = array_map('strval', array_keys($app->r['holdings'])); sort($held);
    $h .= $held ? '<form id="whatif" class="grid"><label class="f">Coin' . select('a', array_combine($held, $held), '') . '</label><label class="f">Amount<input name="q" inputmode="decimal" autocomplete="off" placeholder="0.00"></label><label class="f">Price in GBP<input name="p" inputmode="decimal" autocomplete="off" placeholder="Current price"></label></form><p id="answer" class="small" style="margin-top:14px" aria-live="polite">' . view_whatif($app, ['a' => $held[0]]) . '</p>' : '<p class="muted">Nothing held to sell.</p>';
    $h .= "</section><section class=\"card\"><div class=\"card-head\"><h2>Income, $label</h2><b>" . pgbp($s['income']) . '</b></div><p class="small muted">' . ($inc ? plural($inc, 'reward or other income item', 'rewards and other income') . ', valued on the day received. This is taxed as income, separately from gains.' : 'No staking rewards or other income recorded.') . '</p></section></div></div>';
    if ($recent) {
        $h .= '<section class="card"><div class="card-head"><h2>30-day rule watch</h2></div><ul class="todo">';
        foreach ($recent as $d) $h .= '<li><span><b>' . e($d['asset']) . '</b> sold ' . dmy($d['day']) . '. Buying it back up to and including ' . dmy(Engine::addDays($d['day'], 30)) . ' changes this gain or loss.</span><span class="n ' . tone($d['gain']) . '">' . psigned($d['gain']) . '</span></li>';
        $h .= '</ul></section>';
    }
    $h .= '<section class="card"><div class="card-head"><h2>Disposals</h2></div>';
    if (!$s['count']) $h .= '<p class="muted">No disposals in this tax year.</p>';
    else {
        $h .= '<div class="tw"><table><thead><tr><th>Date</th><th>Coin</th><th class="n">Amount</th><th class="n">Proceeds</th><th class="n">Cost</th><th class="n">Fees</th><th class="n">Gain</th><th>How cost was matched</th></tr></thead><tbody>';
        foreach ($s['disposals'] as $d) {
            $m = ''; foreach ($d['matches'] as $x) $m .= '<div class="' . ($x['rule'] === 'missing' ? 'bad' : 'muted') . '">' . RULES[$x['rule']] . ': ' . pqty($x['qty']) . ($x['rule'] === 'missing' ? '' : ' at ' . pgbp($x['cost'])) . ($x['rule'] === '30-day' ? ', ' . dmy($x['date']) : '') . '</div>';
            $h .= '<tr><td class="nw">' . dmy($d['day']) . '</td><td><b>' . e($d['asset']) . '</b></td><td class="n">' . pqty($d['qty']) . '</td><td class="n">' . pgbp($d['proceeds']) . '</td><td class="n">' . pgbp($d['cost']) . '</td><td class="n">' . pgbp($d['fees']) . '</td><td class="n ' . tone($d['gain']) . '">' . psigned($d['gain']) . "</td><td class=\"small\">$m</td></tr>";
        }
        $h .= '</tbody></table></div>';
    }
    return $h . '</section><p class="foot">An estimate to help you plan and check, not tax advice. Uses HMRC\'s same-day, 30-day and pooling rules. Loans, liquidity pools, gifts to a spouse and margin trading need separate treatment.</p>';
}

function view_whatif(App $app, array $g): string
{
    $s = function ($k) use ($g) { return is_string($g[$k] ?? null) ? $g[$k] : ''; };
    $a = $s('a'); $h = $app->r['holdings'][$a] ?? null; $q = Importers::num($s('q')); $p = Importers::num($s('p')) ?? $app->live[$a]['gbp'] ?? null;
    if (!$h) return '';
    if (!$q || $q < 0) return '<span class="muted">You hold ' . pqty($h['qty']) . ' ' . e($a) . '. Enter an amount to see the gain and tax.</span>';
    if ($p === null) return '<span class="muted">Enter a price, or update prices first.</span>';
    if ($q > $h['qty'] * 1.000000001) return '<span class="bad">You only hold ' . pqty($h['qty']) . ' ' . e($a) . '.</span>';
    $y = Engine::taxYear(App::today()); $b = $app->band(); $x = Engine::yearSummary($app->r, $y, $b);
    $z = Engine::yearSummary(Engine::compute(array_merge($app->txs, [['id' => 'whatif', 'type' => 'trade', 'date' => gmdate('Y-m-d\TH:i:s\Z'), 'outAsset' => $a, 'outQty' => $q, 'inAsset' => 'GBP', 'inQty' => $p * $q]]), [$app, 'priceOn']), $y, $b);
    $d = $z['net'] - $x['net'];
    return 'Selling for <b>' . pgbp($p * $q) . '</b> makes a ' . ($d < 0 ? 'loss' : 'gain') . ' of <b class="' . tone($d) . '">' . psigned($d) . '</b>, adds <b>' . pgbp($z['tax'] - $x['tax']) . '</b> of tax and leaves <b>' . pgbp($z['allowanceLeft'], 0) . '</b> of this year\'s allowance.';
}

function view_import(App $app): string
{
    $p = $_SESSION['import'] ?? null;
    if (!$p || $app->demo) return '<section class="card"><div class="card-head"><h2>Import transactions</h2><a href="' . e(url(['page' => 'template'])) . '">Download a blank template</a></div><form method="post" action="index.php" enctype="multipart/form-data" class="drop" id="drop">' . csrf() . '<input type="hidden" name="do" value="upload"><b>Drop a CSV here</b><span class="muted">Crypto.com App, CoinTracking, Coinbase and Kraken ledger exports are recognised. For anything else you match up the columns yourself.</span><input type="file" name="file" accept=".csv,.txt,text/csv" required aria-label="CSV file"><button class="btn primary">Continue</button></form></section>'
        . '<section class="card"><div class="card-head"><h2>Before you start</h2></div><ul class="stack" style="padding-left:18px;margin:0"><li>Export your full history from every exchange and wallet, not just this year. Cost carries forward from your first purchase.</li><li>On Kraken choose the ledger export, not the trades export.</li><li>Importing an overlapping file again is safe. Rows already here are skipped.</li></ul></section>';
    if (!$p['mapped']) {
        $hd = $p['rows'][$p['h']]; $cols = ['' => 'Not in this file']; foreach ($hd as $i => $c) $cols[$i] = $c !== '' ? $c : 'Column ' . ($i + 1);
        $h = '<section class="card"><div class="card-head"><h2>Match the columns in ' . e($p['name']) . '</h2></div><form method="post" action="index.php" class="stack">' . csrf() . '<input type="hidden" name="do" value="map"><p class="muted">Use either the received and sent columns, or the coin, amount, side and total columns. Leave the rest blank.</p><div class="grid">';
        foreach (Importers::FIELDS as $k => $f) $h .= '<label class="f">' . $f[0] . select('map_' . $k, $cols, $p['map'][$k] ?? '') . '</label>';
        $h .= '</div><div class="grid"><label class="f">Dates like 03/04/2025 mean' . select('order', ['dmy' => '3 April', 'mdy' => '4 March'], $p['opts']['order']) . '</label><label class="f">Times are in' . select('zone', ['utc' => 'UTC', 'london' => 'UK local time'], $p['opts']['zone']) . '</label><label class="f">Wallet or exchange name<input name="wallet" value="' . e($p['opts']['wallet']) . '"></label></div><div class="tw"><table><thead><tr>';
        foreach ($hd as $c) $h .= '<th>' . e($c) . '</th>';
        $h .= '</tr></thead><tbody>';
        foreach (array_slice($p['rows'], $p['h'] + 1, 3) as $r) { $h .= '<tr>'; foreach ($r as $c) $h .= '<td class="small">' . (preg_match('/^[-+£$€\s]*[\d,]*\.?\d+(\s*[A-Za-z]{2,6})?$/u', trim($c)) ? pv(e($c)) : e($c)) . '</td>'; $h .= '</tr>'; }
        return $h . '</tbody></table></div><div class="actions"><button class="btn primary">Preview</button></div></form><div class="under">' . act('cancel-import', 'Cancel') . '</div></section>';
    }
    if ($p['kind'] === 'cryptocom' || $p['kind'] === 'coinbase') return view_cryptocom($app->preview(), $p);
    $r = $app->preview(); $by = array_count_values(array_column($r['fresh'], 'type')); $n = count($r['fresh']); $dup = count($r['txs']) - $n;
    $real = $quiet = [];
    foreach ($r['skipped'] as $s) if (preg_match('/no tax effect|Pending duplicate|already imported/', $s['reason'])) $quiet[] = $s; else $real[] = $s;
    $h = '<section class="card"><div class="card-head"><h2>' . plural($n, 'new transaction', 'new transactions') . ' from ' . e($r['source']) . '</h2></div><div class="stack"><dl class="sum" style="max-width:420px">';
    foreach ($by as $k => $c) $h .= '<dt>' . TYPES[$k] . "</dt><dd>$c</dd>";
    if ($dup) $h .= "<dt class=\"muted\">Already here, will be skipped</dt><dd class=\"muted\">$dup</dd>";
    $h .= '</dl>';
    if ($r['skipped']) {
        $h .= '<details' . ($real ? ' open' : '') . '><summary>' . ($real ? plural(count($real), 'row', 'rows') . ' could not be imported' : plural(count($quiet), 'row', 'rows') . ' left out on purpose') . '</summary><div class="scroll" style="margin-top:10px"><table><tbody>';
        foreach (array_merge($real, $quiet) as $s) $h .= '<tr><td class="small" style="min-width:220px">' . hush($s['reason']) . '</td><td class="small muted">' . hush(clip($s['row'], 180)) . '</td></tr>';
        $h .= '</tbody></table></div></details>';
    }
    if ($p['kind'] === 'cointracking') $h .= '<form method="post" action="index.php" class="row">' . csrf() . '<input type="hidden" name="do" value="on-top"><label class="f" style="flex:1">CoinTracking counts fees as already inside each amount. List any exchanges where you entered the fee on top instead<input name="onTop" placeholder="Coinbase, Binance" value="' . e($p['opts']['onTop'] ?? '') . '"></label><button class="btn" style="align-self:end">Apply</button></form>';
    if (!empty($by['transfer'])) $h .= '<p class="small muted">Deposits and withdrawals are treated as moves between your own wallets. If any were payments or gifts, change their type afterwards.</p>';
    return $h . '</div><div class="actions">' . act('cancel-import', 'Cancel') . ($p['kind'] === 'mapped' ? act('remap', 'Back to columns') : '') . act('commit', "Import $n", 'btn primary', [], $n ? '' : 'disabled') . '</div></section>';
}

function view_backups(App $app, int $at): string
{
    if (!$app->backup->on()) return '<p class="muted">Everything is stored in one file on this computer. Keep a backup somewhere else too.' . ($at ? ' Last backup ' . gmdate('j M Y', $at) . '.' : '') . '</p>';
    $when = function (int $t) { return $t ? (new DateTime('@' . $t))->setTimezone(new DateTimeZone('Europe/London'))->format('j M Y, H:i') : 'Never'; };
    return '<p class="muted">The server makes a full copy after every change: transactions you add, edit, delete, import or restore. Those copies are on the same server, so download one to your PC now and then too.</p><dl class="sum" style="max-width:420px"><dt>Last automatic backup</dt><dd>' . $when($app->backup->last()) . '</dd>'
        . '<dt>Last download</dt><dd>' . $when($at) . '</dd><dt>Backups on the server</dt><dd>' . count($app->backup->files()) . '</dd></dl>';
}

function short(string $address): string { return substr($address, 0, 6) . '…' . substr($address, -4); }
function ago(int $t): string { return $t ? (new DateTime('@' . $t))->setTimezone(new DateTimeZone('Europe/London'))->format('j M Y, H:i') : 'never'; }

/** What the validator has paid out: totals for each tax year, then every payment. Other rewards, such as Crypto.com's, are on the Tax page. */
function view_staking(App $app): string
{
    if ($app->demo) return '<section class="card"><h2>Staking rewards</h2><p class="muted">The sample has no validator. Switch to your own data to see yours.</p></section>';
    $all = $app->wallets(); $many = count($all) > 1; $i = $all[1]->info(); $set = $many || $i['address'] !== ''; $wallet = '<a class="btn" href="' . e(url(['page' => 'wallet'])) . '">' . (!$set ? 'Set up' : 'Wallet settings') . '</a>';
    $list = array_reverse(array_values(array_filter($app->txs, function ($t) { return ($t['source'] ?? '') === 'etherscan' && $t['type'] === 'income'; })));
    $wait = 0; foreach ($all as $s) $wait += $s->count('ask') + $s->count('new');
    $h = $wait ? '<div class="notice"><span><b>' . plural($wait, 'payment is', 'payments are') . ' waiting for you.</b> Not counted here yet.</span><a class="btn" href="' . e(url(['page' => 'wallet'])) . '">Have a look</a></div>' : '';
    if (!$list) return $h . '<section class="card empty"><h2>No staking rewards yet</h2><p>' . (!$set ? 'Add your validator\'s wallet and its income shows up here.' : 'Income from your validator shows up here once it\'s added.') . '</p>' . $wallet . '</section>';
    $eth = $gbp = 0.0; $none = 0; $years = $by = []; $names = Staking::names($app->store); $rows = '';
    $of = function ($t) use ($names, $all) { return $names[$t['id']] ?? ($t['wallet'] ?? '' ?: $all[1]->name()); };
    foreach ($list as $t) $many = $many || $of($t) !== $all[1]->name(); // a removed wallet's payments still count
    $live = $app->live['ETH']['gbp'] ?? null;
    foreach ($list as $t) {
        $d = Engine::ukDay($t['date']); $y = Engine::taxYear($d); $v = Engine::valueOf($t, [$app, 'priceOn']); $q = (float)$t['inQty']; $p = explode(':', $t['id']);
        $eth += $q; $gbp += $v ?? 0; $none += $v === null ? 1 : 0; $years[$y] = [($years[$y][0] ?? 0) + 1, ($years[$y][1] ?? 0) + $q, ($years[$y][2] ?? 0) + ($v ?? 0)];
        $w = $of($t); $by[$w][$y] = ($by[$w][$y] ?? 0) + ($v ?? 0); $by[$w]['n'] = ($by[$w]['n'] ?? 0) + 1; $by[$w]['eth'] = ($by[$w]['eth'] ?? 0) + $q; $by[$w]['all'] = ($by[$w]['all'] ?? 0) + ($v ?? 0);
        $what = Staking::KINDS[$p[1] ?? ''] ?? TYPES['income']; $link = isset($p[2]) && ($p[1] === 't' || $p[1] === 'i') ? 'tx/' . $p[2] : (isset($p[2]) && $p[1] === 'b' ? 'block/' . $p[2] : '');
        $rows .= '<tr><td class="nw">' . dmy($d) . '</td>' . ($many ? '<td class="nw">' . e($w) . '</td>' : '') . '<td>' . e($what) . '</td><td class="n">' . pqty($q) . ' ETH</td><td class="n">' . ($v === null ? '<span class="warnmark">!</span>No price' : pgbp($v)) . '</td><td class="n">' . pgbp($live === null ? null : $q * $live) . '</td><td class="n small">' . ($link !== '' ? '<a href="https://etherscan.io/' . e($link) . '" target="_blank" rel="noopener noreferrer">Etherscan</a> · ' : '') . '<a href="' . e(url(['page' => 'edit', 'id' => $t['id']])) . '">Edit</a></td></tr>';
    }
    $now = Engine::taxYear(App::today()); $years += [$now => [0, 0.0, 0.0]]; krsort($years);
    $tile = function ($y) use ($years) { [$n, $q, $v] = $years[$y] ?? [0, 0.0, 0.0]; return '<div><div class="l">Tax year ' . Engine::taxYearLabel($y) . '</div><div class="v">' . pgbp($v) . '</div><div class="s">' . pqty(round($q, 6)) . ' ETH</div></div>'; };
    $h .= '<section class="kpis"><div><div class="l">Staking rewards so far</div><div class="v">' . pgbp($gbp) . '</div><div class="s">' . pqty(round($eth, 6)) . ' ETH, valued on the day each payment arrived</div></div>' . $tile($now) . $tile($now - 1)
        . '<div><div class="l">Worth now</div><div class="v">' . pgbp($live === null ? null : $eth * $live) . '</div><div class="s">all of it, at today\'s price</div></div></section>';
    if ($many) {
        $h .= '<section class="card"><div class="card-head"><h2>By wallet</h2>' . $wallet . '</div><div class="tw"><table><thead><tr><th>Wallet</th><th class="n">Payments</th><th class="n">ETH</th><th class="n">' . Engine::taxYearLabel($now) . '</th><th class="n">' . Engine::taxYearLabel($now - 1) . '</th><th class="n">All income</th></tr></thead><tbody>';
        foreach ($all as $s) { $x = $s->info(); $k = $s->name(); $by += [$k => []]; $notes[$k] = $x['address'] === '' ? 'No address yet' : short($x['address']) . ', ' . ($x['at'] ? 'synced ' . ago((int)$x['at']) : 'not synced yet'); }
        ksort($by, SORT_NATURAL);
        foreach ($by as $k => $x) $h .= '<tr><td>' . e($k) . '<div class="small muted">' . e($notes[$k] ?? 'No longer followed') . '</div></td><td class="n">' . ($x['n'] ?? 0) . '</td><td class="n">' . pqty(round($x['eth'] ?? 0, 8)) . '</td><td class="n">' . pgbp($x[$now] ?? 0) . '</td><td class="n">' . pgbp($x[$now - 1] ?? 0) . '</td><td class="n">' . pgbp($x['all'] ?? 0) . '</td></tr>';
        $h .= '<tr><td><b>Total</b></td><td class="n"><b>' . count($list) . '</b></td><td class="n"><b>' . pqty(round($eth, 8)) . '</b></td><td class="n"><b>' . pgbp($years[$now][2]) . '</b></td><td class="n"><b>' . pgbp($years[$now - 1][2] ?? 0) . '</b></td><td class="n"><b>' . pgbp($gbp) . '</b></td></tr></tbody></table></div></section>';
    }
    $h .= '<section class="card"><div class="card-head"><h2>By tax year</h2>' . ($many ? '' : $wallet) . '</div><div class="tw"><table><thead><tr><th>Tax year</th><th class="n">Payments</th><th class="n">ETH</th><th class="n">Income</th></tr></thead><tbody>';
    foreach ($years as $y => [$n, $q, $v]) $h .= '<tr><td><a href="' . e(url(['page' => 'tax', 'year' => $y])) . '">' . Engine::taxYearLabel($y) . '</a></td><td class="n">' . $n . '</td><td class="n">' . pqty(round($q, 8)) . '</td><td class="n">' . pgbp($v) . '</td></tr>';
    $h .= '<tr><td><b>Total</b></td><td class="n"><b>' . count($list) . '</b></td><td class="n"><b>' . pqty(round($eth, 8)) . '</b></td><td class="n"><b>' . pgbp($gbp) . '</b></td></tr></tbody></table></div>'
        . ($none ? '<p class="small" style="margin-top:12px"><span class="warnmark">!</span>' . plural($none, 'payment has', 'payments have') . ' no price yet and ' . ($none === 1 ? 'counts' : 'count') . ' as £0. <button class="link" data-sync="history">Look up</button></p>' : '')
        . '<p class="small muted" style="margin-top:12px">' . ($many ? 'Only what your validators paid into your wallets. Rewards still inside a validator' : 'Only what your validator paid into your wallet. Rewards still inside the validator') . ' aren\'t counted, and neither are other rewards such as Crypto.com\'s. The Tax page adds those other rewards to its income figure.' . ($i['at'] && !$many ? ' Last synced ' . ago((int)$i['at']) . '.' : '') . '</p></section>';
    return $h . '<section class="card"><div class="card-head"><h2>Every payment</h2></div><div class="tw"><table><thead><tr><th>Date</th>' . ($many ? '<th>Wallet</th>' : '') . '<th>What</th><th class="n">Amount</th><th class="n">Income</th><th class="n">Worth now</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
}

/** The staking wallet: what the sync found, what adding it would change, and its settings. */
function view_wallet(App $app): string
{
    if ($app->demo) return '<section class="card"><h2>Staking wallet</h2><p class="muted">Switch to your own data to use this.</p></section>';
    $all = $app->wallets(); $h = ''; $first = $all[1]->info()['address'] === '' && count($all) === 1;
    foreach ($all as $s) $h .= wallet_part($app, $s, count($all) > 1);
    if ($first) return $h;
    $key = $all[1]->hasKey();
    return $h . '<section class="card"><div class="card-head"><h2>Add another wallet</h2></div><form method="post" action="index.php" class="stack" autocomplete="off">' . csrf() . '<input type="hidden" name="do" value="stake-save"><input type="hidden" name="w" value="new"><p class="muted">For another validator that pays into a different address. It gets its own first look, and nothing changes for the wallets you already have.</p><label class="f">Name (optional)<input name="name" maxlength="40" autocomplete="off"></label><label class="f">Address the validator pays into<input name="address" placeholder="0x…" spellcheck="false" required></label><label class="f">Etherscan API key' . ($key ? ' (optional)' : '') . '<input type="password" name="key" autocomplete="new-password" placeholder="' . ($key ? 'Leave empty to use the key you\'ve already saved' : 'Free from your Etherscan account, under API Keys') . '"></label><div class="row"><button class="btn">Add wallet</button></div></form></section>';
}

/** One wallet on that page: what's waiting for you, then its settings. */
function wallet_part(App $app, Staking $s, bool $many): string
{
    $i = $s->info(); $new = $s->items('new'); $ask = $s->items('ask'); $h = ''; $slot = '<input type="hidden" name="w" value="' . $s->slot() . '">'; $own = $s->hasOwnKey(); $extra = $s->slot() > 1; $at = $many ? ' · ' . e($s->name()) : '';
    $link = function ($x) { $p = explode(':', $x['id']); return '<a href="https://etherscan.io/' . ($x['kind'] === 't' || $x['kind'] === 'i' ? 'tx/' . e($p[2]) : 'block/' . (int)$x['block']) . '" target="_blank" rel="noopener noreferrer">Etherscan</a>'; };
    $day = function ($x) { return Engine::ukDay(gmdate('Y-m-d\TH:i:s\Z', (int)$x['at'])); };
    if ($ask) {
        $h .= '<section class="card"><div class="card-head"><h2><span class="warnmark" aria-hidden="true">!</span>Is this income?' . $at . '</h2></div><p class="muted" style="margin-bottom:12px">These could be ETH you sent in yourself, or your deposit coming back. Neither counts as income.</p><div class="tw"><table><thead><tr><th>Date</th><th>What</th><th class="n">Arrived</th><th>How much was income</th></tr></thead><tbody>';
        foreach ($ask as $x) $h .= '<tr><td class="nw">' . dmy($day($x)) . '</td><td>' . ($x['kind'] !== 'w' ? 'Payment from ' . e(substr($x['who'], 0, 8) . '…' . substr($x['who'], -6)) : Staking::KINDS[$x['kind']]) . '<div class="small muted">' . hush($x['why']) . ' ' . $link($x) . '</div></td><td class="n">' . pqty((float)$x['eth']) . ' ETH</td><td><form method="post" action="index.php" class="stack" style="gap:8px">' . csrf() . $slot . '<input type="hidden" name="do" value="stake-decide"><input type="hidden" name="id" value="' . e($x['id']) . '"><div class="row" style="flex-wrap:nowrap"><input class="pvi" name="income" inputmode="decimal" aria-label="ETH that was income" style="width:130px" value="' . e($x['kind'] === 'w' ? qty((float)$x['income']) : '') . '"><button class="btn" name="is" value="yes">Income</button><button class="btn" name="is" value="no">Not income</button></div>'
            . ($x['who'] !== '' ? '<label class="small muted"><input type="checkbox" name="sender" value="1"> Same answer for this sender from now on</label>' : '') . '</form></td></tr>';
        $h .= '</tbody></table></div></section>';
    }
    if ($new) {
        $txs = $s->txsFor($new); $after = Engine::compute(array_merge($app->txs, $txs), [$app, 'priceOn']); $sum = $years = []; $ids = '';
        foreach ($new as $x) { $ids .= '<input type="hidden" name="id[]" value="' . e($x['id']) . '">'; $sum[$x['kind']] = [($sum[$x['kind']][0] ?? 0) + 1, ($sum[$x['kind']][1] ?? 0) + $x['income']]; $years[Engine::taxYear($day($x))] = 1; }
        ksort($years); $was = $app->r['holdings']['ETH']['qty'] ?? 0.0; $now = $after['holdings']['ETH']['qty'] ?? 0.0; $gaps = count($after['needs']) - count($app->r['needs']);
        $h .= '<section class="card"><div class="card-head"><h2>' . plural(count($new), 'payment', 'payments') . ' to add' . $at . '</h2></div><div class="stack"><p class="muted">' . ($many ? 'These aren\'t' : 'Nothing is') . ' in your records yet. This is what adding ' . (count($new) === 1 ? 'it' : 'them') . ' would change.</p><dl class="sum" style="max-width:520px">';
        foreach ($sum as $k => [$c, $q]) $h .= '<dt>' . Staking::KINDS[$k] . ' × ' . $c . '</dt><dd>' . pqty($q) . ' ETH</dd>';
        $h .= '<dt class="t">ETH you hold, now ' . pqty(round($was, 6)) . '</dt><dd class="t">' . pqty(round($now, 6)) . '</dd></dl><div class="tw"><table><thead><tr><th>Tax year</th><th class="n">Reward income now</th><th class="n">After</th><th class="n">Net gain now</th><th class="n">After</th></tr></thead><tbody>';
        foreach (range(min(array_keys($years)), Engine::taxYear(App::today())) as $y) { $a = Engine::yearSummary($app->r, $y, $app->band()); $b = Engine::yearSummary($after, $y, $app->band()); $h .= '<tr><td>' . Engine::taxYearLabel($y) . (in_array($y, $app->reportedYears(), true) ? ' <span class="warnmark">!</span>already reported' : '') . '</td><td class="n">' . pgbp($a['income']) . '</td><td class="n"><b>' . pgbp($b['income']) . '</b></td><td class="n">' . pgbp($a['net']) . '</td><td class="n">' . pgbp($b['net']) . '</td></tr>'; }
        $h .= '</tbody></table></div>' . ($gaps > 0 ? '<p class="small"><span class="warnmark">!</span>' . plural($gaps, 'payment has', 'payments have') . ' no price yet and ' . ($gaps === 1 ? 'counts' : 'count') . ' as £0 here. <button class="link" data-sync="history">Look up</button></p>' : '') . '<details' . (count($new) <= 30 ? ' open' : '') . '><summary>Every payment</summary><div class="tw" style="margin-top:10px"><table><thead><tr><th>Date</th><th>What</th><th class="n">Income</th><th class="n">Value that day</th><th></th></tr></thead><tbody>';
        foreach ($new as $k => $x) { $v = Engine::valueOf($txs[$k], [$app, 'priceOn']); $h .= '<tr><td class="nw">' . dmy($day($x)) . '</td><td>' . Staking::KINDS[$x['kind']] . ($x['kind'] === 'w' ? ' ' . e($x['validator']) : '') . '</td><td class="n">' . pqty((float)$x['income']) . ' ETH</td><td class="n">' . ($v === null ? 'No price' : pgbp($v)) . '</td><td class="n small">' . $link($x) . '</td></tr>'; }
        $h .= '</tbody></table></div></details></div><form method="post" action="index.php" class="actions">' . csrf() . $slot . $ids . '<input type="hidden" name="do" value="stake-accept"><button class="btn primary">Add ' . plural(count($new), 'payment', 'payments') . '</button></form></section>';
    }
    $h .= '<section class="card"><div class="card-head"><h2>' . ($many || $s->named() ? e($s->name()) : 'Staking wallet') . '</h2>' . ($s->ready() ? act('stake-sync', 'Sync now', $new || $ask ? 'btn' : 'btn primary', ['w' => (string)$s->slot()]) : '') . '</div><div class="stack">';
    if ($i['error'] !== '') $h .= '<p><span class="warnmark">!</span>' . e($i['error']) . '</p>';
    $h .= '<p class="muted">' . ($i['auto'] ? 'Income is added by itself. Anything unclear waits here for you.' : 'The first sync only shows what it finds. Nothing is added until you say so. After that, income is added by itself.') . ' Only what reaches this address is counted, not rewards still inside the validator.' . ($i['at'] ? ' Last synced ' . ago((int)$i['at']) . '.' : '') . '</p>'
        . '<form method="post" action="index.php" class="stack" autocomplete="off">' . csrf() . $slot . '<input type="hidden" name="do" value="stake-save"><label class="f">Name<input name="name" value="' . e($s->name()) . '" maxlength="40" autocomplete="off" required></label><label class="f">Address the validator pays into<input name="address" value="' . e($i['address']) . '" placeholder="0x…" spellcheck="false"></label><label class="f">Etherscan API key<input type="password" name="key" autocomplete="new-password" placeholder="' . ($own ? 'Saved. Type a new one to replace it' : ($s->hasKey() ? 'Uses the first wallet\'s key. Type one to give this wallet its own' : 'Free from your Etherscan account, under API Keys')) . '"></label>'
        . ($own ? '<label class="small muted"><input type="checkbox" name="forget" value="1"> ' . ($extra ? 'Delete this key and use the first wallet\'s' : 'Delete the saved key' . ($many ? '. Wallets without their own key use it too' : '')) . '</label>' : '') . '<p class="small muted">The key stays on ' . ($app->backup->on() ? 'the server' : 'this computer') . '. It\'s never shown again and isn\'t in your backups.' . ($i['address'] !== '' ? ' Changing the address starts over with a new first look.' : '') . '</p><div class="row"><button class="btn' . ($s->ready() ? '' : ' primary') . '">Save</button></div></form>' . ($extra ? '<div class="row" style="justify-content:space-between"><p class="small muted">Removing it stops the syncing. Payments already in your list stay there.</p>' . act('stake-remove', 'Remove wallet', 'btn danger', ['w' => (string)$s->slot()], 'data-confirm="Click again to remove"') . '</div>' : '') . '</div></section>';
    return $h;
}

/** Everything found in your own wallets that you haven't explained yet. */
function view_activity(App $app): string
{
    if ($app->demo) return '<section class="card"><h2>New transactions</h2><p class="muted">Switch to your own data to use this.</p></section>';
    $a = $app->activity(); $w = $a->watched(); $s = $a->state(); $h = ''; $ask = $a->items('ask');
    $list = function (array $m, string $sign) { $o = []; foreach ($m as $c => $q) $o[] = $sign . pamount($q, (string)$c); return implode(', ', $o); };
    $what = function (array $x) use ($a, $list) { $s = $a->sums($x); return implode(', ', array_filter([$list($s['in'], '+'), $list($s['out'], '−'), $s['in'] || $s['out'] ? '' : $list($s['inside'], '')])) ?: 'No coins moved'; };
    $day = function (array $x) { return Engine::ukDay(gmdate('Y-m-d\TH:i:s\Z', $x['at'])); };
    $link = function (array $x) { return '<a href="https://etherscan.io/tx/' . e($x['hash']) . '" target="_blank" rel="noopener noreferrer">Etherscan</a>'; };
    if ($w) {
        $all = ''; $sure = 0;
        foreach ($ask as $x) if ($x['suggest'] !== null) { $all .= '<input type="hidden" name="s[' . e($x['hash']) . ']" value="' . e($x['suggest']) . '">'; $sure++; }
        $h .= '<section class="card"><div class="card-head"><h2>New transactions</h2><div class="row">' . ($sure > 1 ? '<form method="post" action="index.php" class="inline">' . csrf() . '<input type="hidden" name="do" value="act-all">' . $all . '<button class="btn" data-confirm="Click again to save ' . $sure . '">Save all ' . $sure . ' suggested answers</button></form>' : '') . act('act-check', 'Check now', 'btn primary') . '</div></div>'
            . '<p class="small muted">' . ($s['at'] ? 'Last checked ' . ago((int)$s['at']) . '. ' : '') . 'Checked every 6 hours. A new transaction shows up about 20 minutes after it happens.' . (!empty($s['late']) ? ' ' . plural((int)$s['late'], 'transaction is', 'transactions are') . ' still being checked.' : '') . '</p>' . ($s['error'] ? '<p class="bad small" role="alert">' . e($s['error']) . '</p>' : '')
            . ($ask ? '' : '<p style="margin-top:12px">' . ($s['at'] ? 'Nothing is waiting for you.' : 'Press Check now for a first look.') . '</p>') . '</section>';
    }
    foreach ($ask as $x) {
        $m = $a->sums($x); $d = $day($x); $c = $a->choices($x); $p = $app->priceOn('ETH', $d); $i = isset($c['withdraw']) ? $a->interest($x) : null;
        $h .= '<section class="card"><div class="card-head"><h2>' . $what($x) . '</h2><span class="small muted">' . dmy($d) . ' · ' . $link($x) . '</span></div><div class="stack" style="grid-template-columns:minmax(0,1fr)"><p>' . hush((string)$x['why']) . '</p>'
            . ($m['fee'] > 0 ? '<p class="small muted">Network fee: ' . pqty($m['fee']) . ' ETH' . ($p === null ? '' : ' (' . ($m['fee'] * $p < 0.01 ? 'under 1p' : pgbp($m['fee'] * $p)) . ')') . '. It\'s recorded with your answer.</p>' : '')
            . (isset($c['deposit']) && in_array($x['suggest'], [null, 'deposit'], true) && array_diff(array_keys($m['out']), Engine::POUND_COINS) ? '<p class="small muted"><span class="warnmark">!</span>HMRC can treat paying a coin into DeFi as selling it. This records it as still yours, so check with an accountant if the coin has gained a lot.</p>' : '')
            . '<form method="post" action="index.php" class="row">' . csrf() . '<input type="hidden" name="do" value="act-answer"><input type="hidden" name="hash" value="' . e($x['hash']) . '">' . select('answer', ($x['suggest'] === null ? ['' => 'What was it?'] : []) + $c, $x['suggest'] ?? '', 'aria-label="What was it?" style="max-width:100%" required')
            . (isset($c['withdraw']) ? '<label class="row small">Interest in it, if taken out of DeFi<input class="pvi" name="interest" inputmode="decimal" autocomplete="off" style="width:130px" value="' . ($i === null ? '' : e(rtrim(rtrim(sprintf('%.8F', $i), '0'), '.'))) . '"></label>' : '') . '<button class="btn primary">Save</button>' . ($x['suggest'] === null ? '' : '<span class="small muted">Suggested: ' . e(Activity::ANSWERS[$x['suggest']]) . '</span>') . '</form></div></section>';
    }
    $h .= '<section class="card"><div class="card-head"><h2>Wallets to watch</h2></div><div class="stack"><p class="muted">New coins in and out of these Ethereum wallets are turned into questions. Nothing is added to your list until you answer.</p>';
    if ($w) {
        $h .= '<div class="tw"><table><tbody>';
        foreach ($w as $k => $v) $h .= '<tr><td><b>' . e($v['name']) . '</b><div class="small muted">' . e(short((string)$k)) . ', from ' . dmy($v['since']) . '</div></td><td class="n">' . act('act-stop', 'Stop watching', 'link', ['address' => $k], 'data-confirm="Click again to stop"') . '</td></tr>';
        $h .= '</tbody></table></div>';
    }
    $first = Activity::firstDay(App::today());
    foreach ($app->wallets() as $v) if (($k = $v->info()['address']) !== '' && !isset($w[$k])) $h .= '<div>' . act('act-watch', 'Watch ' . e($v->name()) . ' (' . e(short($k)) . ')', 'btn', ['address' => $k, 'name' => $v->name(), 'since' => $first]) . '</div>';
    $h .= '<details><summary>Watch another wallet</summary><form method="post" action="index.php" class="stack" style="margin-top:12px" autocomplete="off">' . csrf() . '<input type="hidden" name="do" value="act-watch"><label class="f">Ethereum address<input name="address" placeholder="0x…" spellcheck="false" required></label><div class="grid pairs"><label class="f">Name<input name="name" placeholder="Ethereum wallet" maxlength="40"></label><label class="f">Look from<input type="date" name="since" value="' . $first . '" required></label></div><div class="row"><button class="btn">Add wallet</button></div></form></details>' . ($a->hasKey() ? '' : '<p class="small"><span class="warnmark">!</span>This needs an Etherscan API key. Add it on the <a href="' . e(url(['page' => 'wallet'])) . '">Staking wallet page</a>.</p>') . '</div></section>';
    if ($spam = $a->items('spam')) {
        $h .= '<section class="card"><details><summary>' . plural(count($spam), 'transaction', 'transactions') . ' set aside as probable spam</summary><p class="small muted" style="margin:10px 0">Don\'t visit any site named in a token. These are left out unless you ask for one.</p><div class="tw"><table><tbody>';
        foreach (array_slice($spam, 0, 100) as $x) { $n = implode(', ', array_unique(array_map(function ($m) { return preg_replace('/[^\x20-\x7e]/', '?', $m['sym']); }, $x['data']['moves']))); $h .= '<tr><td class="nw">' . dmy($day($x)) . '</td><td>' . e(clip($n, 40)) . '<div class="small muted">' . e((string)$x['why']) . '</div></td><td class="n">' . act('act-again', 'Ask me about it', 'link', ['hash' => $x['hash']]) . '</td></tr>'; }
        $h .= '</tbody></table></div></details></section>';
    }
    if ($done = array_filter($a->items('done'), function ($x) { return $x['answer'] !== 'skip'; })) {
        $h .= '<section class="card"><details><summary>' . plural(count($done), 'answer', 'answers') . ' so far</summary><div class="tw" style="margin-top:10px"><table><tbody>';
        foreach (array_slice($done, 0, 200) as $x) $h .= '<tr><td class="nw">' . dmy($day($x)) . '</td><td>' . $what($x) . '<div class="small muted">' . hush(Activity::ANSWERS[$x['answer']] ?? (string)$x['why']) . '</div></td><td class="n small">' . $link($x) . ' · ' . act('act-again', 'Change', 'link', ['hash' => $x['hash']], 'data-confirm="Click again to take it back"') . '</td></tr>';
        $h .= '</tbody></table></div></details></section>';
    }
    return $h;
}

function view_settings(App $app, array $g): string
{
    $ids = $app->store->get('ids', []); $find = is_string($g['find'] ?? null) ? $g['find'] : ''; $at = $app->store->get('backupAt', 0);
    $h = '<section class="card"><div class="card-head"><h2>Backup</h2></div><div class="stack">' . view_backups($app, $at) . '<div class="row">' . act('backup', 'Download backup', 'btn primary')
        . '</div><form method="post" action="index.php" enctype="multipart/form-data" class="row">' . csrf() . '<input type="hidden" name="do" value="restore"><input type="file" name="file" accept=".json" required aria-label="Backup file" style="width:auto"><button class="btn">Restore this file</button></form><p class="small muted">Restoring replaces what\'s here. Backups from the earlier single-file version work too.</p></div></section>'
        . '<section class="card"><div class="card-head"><h2>Price source for each coin</h2></div><p class="muted" style="margin-bottom:12px">Different coins can share a ticker. If a price looks wrong, pick the right one here.</p>';
    if (!$app->r['timeline']) $h .= '<p class="muted">Coins appear here once you add transactions.</p>';
    else {
        $assets = array_map('strval', array_keys($app->r['timeline'])); sort($assets);
        $h .= '<div class="tw"><table><thead><tr><th>Coin</th><th>CoinGecko entry</th><th></th></tr></thead><tbody>';
        foreach ($assets as $a) {
            $id = Prices::idFor($a, $ids); $found = '';
            if ($find === $a && !$app->demo) {
                try {
                    foreach ((new Prices($app->store))->search($a) as $c) $found .= '<div>' . act('setid', e($c['name']) . ' (' . e($c['symbol']) . ')' . (empty($c['market_cap_rank']) ? '' : ' #' . (int)$c['market_cap_rank']), 'link', ['asset' => $a, 'cid' => $c['id']]) . '</div>';
                    $found = $found ?: '<span class="muted">No matches.</span>';
                } catch (Paused $e) { $found = '<span class="muted">CoinGecko is limiting requests. Try again in a minute.</span>'; } catch (PriceError $e) { $found = '<span class="bad">' . e($e->getMessage()) . '</span>'; }
                $found = '<div class="stack" style="margin-top:8px;gap:6px">' . $found . '</div>';
            }
            $h .= '<tr><td><b>' . e($a) . '</b></td><td>' . ($id ? e($id) : '<span class="warnmark">!</span>Not set') . $found . '</td><td class="n"><a href="' . e(url(['page' => 'settings', 'find' => $a])) . '">Find</a></td></tr>';
        }
        $h .= '</tbody></table></div>';
    }
    if (!$app->demo) { $w = $app->wallets()[1]->info(); $c = count($app->wallets()); $h .= '</section><section class="card"><div class="card-head"><h2>Staking wallet' . ($c > 1 ? 's' : '') . '</h2><a class="btn" href="' . e(url(['page' => 'wallet'])) . '">' . ($w['address'] === '' ? 'Set up' : 'Open') . '</a></div><p class="muted">' . ($c > 1 ? 'Reads the income of ' . $c . ' wallets from Etherscan.' : ($w['auto'] ? 'Income from your validator is added by itself. Last synced ' . ago((int)$w['at']) . '.' : 'Adds the income from your own Ethereum validator, read from Etherscan.')) . '</p>'; }
    $h .= '</section><section class="card"><div class="card-head"><h2>What USD means in your records</h2></div><form method="post" action="index.php" class="stack">' . csrf() . '<input type="hidden" name="do" value="usd"><p class="muted">Many exports write USD for a dollar stablecoin such as USDT or USDC. HMRC taxes stablecoins like any other coin, so buying ETH with one counts as selling the stablecoin. Your records themselves aren\'t changed.</p><div class="row">'
        . select('usd', ['cash' => 'Real US dollars', 'coin' => 'A dollar stablecoin (shown as USDT)'], $app->usdAsCoin() ? 'coin' : 'cash', 'aria-label="What USD means" data-submit') . '<noscript><button class="btn">Save</button></noscript></div></form>';
    return $h . '</section><section class="card"><div class="card-head"><h2>Start again</h2></div><div class="row" style="justify-content:space-between"><p class="muted">Deletes every transaction.</p>' . act('wipe', 'Delete everything', 'btn danger', ['confirm' => '1'], 'data-confirm="Click again to delete"' . ($app->txs && !$app->demo ? '' : ' disabled')) . '</div></section>';
}
