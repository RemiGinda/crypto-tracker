<?php
class App
{
    public $store, $backup, $demo, $txs, $prices, $live, $liveAt, $r;
    private $chartPrices = [], $ids = [];

    public function __construct(Store $store, Backup $backup) { $this->store = $store; $this->backup = $backup; $this->demo = !empty($_SESSION['demo']); }

    public function load(): void
    {
        if ($this->demo) { $d = Demo::data(self::today()); [$this->txs, $this->prices, $this->live, $this->liveAt] = [$d['txs'], $d['prices'], $d['live'], $d['liveAt']]; }
        else { $this->txs = $this->usdAsCoin() ? array_map([self::class, 'dollarsToCoin'], $this->store->txs()) : $this->store->txs(); $this->prices = $this->store->prices(); $this->live = $this->store->live(); $this->liveAt = $this->store->get('liveAt', 0); $this->chartPrices = $this->store->chartPrices(); $this->ids = $this->store->get('ids', []); }
        $this->r = Engine::compute($this->txs, [$this, 'priceOn']);
    }
    public static function today(): string { return Engine::ukDay(gmdate('Y-m-d\TH:i:s\Z')); }
    public function priceOn(string $asset, string $day, int $back = 4): ?float
    {
        if (!isset($this->prices[$asset])) return null;
        for ($i = 0; $i <= $back; $i++) { $v = $this->prices[$asset][$i ? Engine::addDays($day, -$i) : $day] ?? null; if ($v !== null) return $v; }
        return null;
    }
    /** For the chart only: falls back to prices that never count towards tax. */
    public function chartPriceOn(string $asset, string $day, int $back = 4): ?float
    {
        $p = $this->prices[$asset] ?? []; $s = $this->chartPrices[Prices::idFor($asset, $this->ids) ?? ''] ?? [];
        if ($p || $s) for ($i = 0; $i <= $back; $i++) { $d = $i ? Engine::addDays($day, -$i) : $day; $v = $p[$d] ?? $s[$d] ?? null; if ($v !== null) return $v; }
        return null;
    }
    /** For the chart only: pounds put into coins (plus) or taken out (minus) on each day. Rewards, swaps and losses aren't money in or out, so they count as performance. */
    public function flows(): array
    {
        $out = [];
        foreach ($this->txs as $t) {
            if ($t['type'] === 'cash') continue;
            $day = Engine::ukDay($t['date']); $f = 0.0; $coin = function ($s) use ($t) { return !empty($t[$s . 'Asset']) && !Engine::isFiat($t[$s . 'Asset']) && ($t[$s . 'Qty'] ?? 0) > 0; };
            $in = $coin('in'); $gone = $coin('out');
            if ($in !== $gone && in_array($t['type'], ['trade', 'spend', 'gift_in', 'gift_out'], true)) $f += ($in ? 1 : -1) * (float)Engine::valueOf($t, [$this, 'priceOn']);
            // A fee paid in money is money put in that bought nothing. One paid in a coin already lowers the value.
            $a = $t['feeAsset'] ?? ''; $q = (float)($t['feeQty'] ?? 0);
            if (Engine::isFiat($a) && $q > 0) $f += (float)($t['feeGbp'] ?? ($a === 'GBP' ? $q : $q * (float)$this->priceOn($a, $day)));
            if ($f != 0) $out[$day] = ($out[$day] ?? 0.0) + $f;
        }
        // Coins sold without a recorded purchase were never in the chart, so their sale isn't money taken out of it.
        foreach ($this->r['issues'] as $i) if ($i['kind'] === 'missing-history') $out[$i['day']] = ($out[$i['day']] ?? 0.0) + $i['qty'] * (float)$this->chartPriceOn((string)$i['asset'], $i['day'], 7);
        return $out;
    }
    /** Many exports write USD for what was really a dollar stablecoin. HMRC taxes those like any other coin. */
    public function usdAsCoin(): bool { return (bool)$this->store->get('usdAsCoin', false); }
    public static function dollarsToCoin(array $t): array
    {
        $hit = false;
        foreach (['inAsset', 'outAsset', 'feeAsset'] as $k) if (($t[$k] ?? '') === 'USD') { $t[$k] = 'USDT'; $hit = true; }
        if ($hit && $t['type'] === 'cash') $t['type'] = isset($t['inAsset'], $t['outAsset']) ? 'trade' : 'transfer';
        return $t;
    }
    private $staking = null;
    /** @return Staking[] every staking wallet by its number */
    public function wallets(): array { return $this->staking ?: ($this->staking = Staking::all($this->store)); }
    private $activity = null;
    public function activity(): Activity { return $this->activity ?: ($this->activity = new Activity($this->store)); }
    private function forgetWallets(): void { foreach ($this->wallets() as $s) $s->forget(); $this->activity()->forget(); }
    public function reportedYears(): array { return $this->demo ? [] : $this->store->reportedYears(); }
    public function band(): string { return $this->store->get('band', 'higher'); }

    /** Latest exchange rates that can be used: currency => [rate, at]. The sample data has none. */
    public function rates(): array { return $this->demo ? [] : array_filter((array)$this->store->get('fx', []), function ($r) { return ($r['rate'] ?? 0) > 0; }); }
    /** The currency picked in the header, or pounds while it has no rate, so pounds are never shown as something else. */
    public function currency(): Currency
    {
        $c = $this->demo ? 'gbp' : $this->store->get('headerCcy', 'gbp'); $r = $this->rates()[$c] ?? null;
        return $r && isset(Currency::ALL[$c]) ? new Currency($c, (float)$r['rate']) : new Currency();
    }
    /** A coin's 24 hour change in that currency, which differs a little from the change in pounds. */
    public function change(string $asset, string $ccy): ?float
    {
        $ch = $ccy === 'gbp' ? $this->live[$asset]['ch'] ?? null : $this->store->get('liveChFx', [])[$asset][$ccy] ?? null;
        return $ch === null ? null : (float)$ch;
    }

    public function handle(): void
    {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!$_POST && !$_FILES && ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) { $this->flash('That file is too big for PHP\'s upload limit.'); $this->go(['page' => 'import']); return; }
            if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) { $this->flash('That page was out of date. Please try again.'); $this->go(); return; }
            $this->post((string)($_POST['do'] ?? ''));
            return;
        }
        $page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'overview';
        if ($page === 'template') { header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename="portfolio-template.csv"'); echo Importers::TEMPLATE; return; }
        $this->load();
        switch ($page) {
            case 'whatif': echo view_whatif($this, $_GET); return;
            case 'export-tx': $this->exportTx(); return;
            case 'export-tax': $this->exportTax((int)($_GET['year'] ?? 0)); return;
            case 'transactions': $body = view_transactions($this, $_GET); break;
            case 'edit': $body = view_edit($this, $_GET); break;
            case 'tax': $body = view_tax($this, $_GET); break;
            case 'report': $reveal = ($_SESSION['reveal'] ?? 0) > time() - 60; unset($_SESSION['reveal']); $body = view_selfassessment($this, $_GET, $reveal); break;
            case 'import': $body = view_import($this); break;
            case 'wallet': $body = view_wallet($this); break;
            case 'staking': $body = view_staking($this); break;
            case 'activity': $body = view_activity($this); break;
            case 'settings': $body = view_settings($this, $_GET); break;
            default: $page = 'overview'; $body = view_overview($this);
        }
        echo page($page, $body, $this, $reveal ?? false);
    }

    private function go(array $q = []): void { header('Location: index.php' . ($q ? '?' . http_build_query($q) : ''), true, 303); }
    private function flash(string $msg, bool $undo = false): void { $_SESSION['flash'] = ['msg' => $msg, 'undo' => $undo]; }
    private function changed(): void { $this->store->set('changedAt', time()); $this->backup->run($this->store); }

    private function post(string $do): void
    {
        $str = function ($k) { return is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : ''; };
        if ($do === 'sync') { $this->sync($str('kind'), $str('first') === '1'); return; }
        if ($do === 'demo' || $do === 'undemo') { $_SESSION['demo'] = $do === 'demo'; $this->go(); return; }
        if ($do === 'theme') { $this->store->set('theme', $this->store->get('theme', 'dark') === 'dark' ? 'light' : 'dark'); parse_str($str('back'), $q); $this->go($q); return; }
        if ($do === 'private') { $this->store->set('private', $str('on') === '1'); if ($str('js') === '1') { http_response_code(204); return; } parse_str($str('back'), $q); $this->go($q); return; }
        if ($do === 'ccy') { if (isset(Currency::ALL[$str('ccy')])) $this->store->set('headerCcy', $str('ccy')); http_response_code(204); return; }
        if ($do === 'reveal') { $_SESSION['reveal'] = time(); $this->go(['page' => 'report', 'year' => $str('year')]); return; } // shows the report once in private mode
        if ($do === 'band') { $this->store->set('band', $str('band') === 'basic' ? 'basic' : 'higher'); $this->go(['page' => 'tax', 'year' => $str('year')]); return; }
        if ($do === 'usd') { $this->store->set('usdAsCoin', $str('usd') === 'coin'); $_SESSION['auto'] = true; $this->go(['page' => 'settings']); return; }
        if ($do === 'upload') { $_SESSION['demo'] = $this->demo = false; $this->upload(); return; }
        if ($this->demo) { $this->flash('The sample can\'t be changed. Switch to your own data first.'); $this->go(); return; }
        switch ($do) {
            case 'reported': case 'unreported':
                $y = (int)$str('year'); $ys = array_diff($this->reportedYears(), [$y]);
                if ($y >= 2009 && $y <= Engine::taxYear(self::today())) { if ($do === 'reported') $ys[] = $y; sort($ys); $this->store->set('reportedYears', $ys); $this->changed(); }
                $this->go(['page' => 'tax', 'year' => $y]); return;
            case 'save-tx': $this->saveTx($str); return;
            case 'stake-save': case 'stake-sync': case 'stake-accept': case 'stake-decide': case 'stake-remove': $this->stake($do, $str); return;
            case 'act-watch': case 'act-stop': case 'act-check': case 'act-answer': case 'act-all': case 'act-again': $this->act($do, $str); return;
            case 'delete':
                if ($t = $this->store->tx($str('id'))) { $_SESSION['undo'] = $t; $this->store->run('DELETE FROM txs WHERE id = ?', [$t['id']]); $this->changed(); $this->flash('Transaction deleted.', true); }
                $this->go(['page' => 'transactions']); return;
            case 'undo':
                if (!empty($_SESSION['undo'])) { $this->store->put($_SESSION['undo']); unset($_SESSION['undo']); $this->changed(); $this->flash('Transaction restored.'); }
                $this->go(['page' => 'transactions']); return;
            case 'map': case 'remap': case 'cancel-import': case 'commit': case 'on-top': case 'cdc-kinds': $this->import($do, $str); return;
            case 'backup':
                $this->store->set('backupAt', time());
                header('Content-Type: application/json'); header('Content-Disposition: attachment; filename="portfolio-backup-' . self::today() . '.json"');
                echo json_encode($this->store->backup()); return;
            case 'restore':
                $f = $_FILES['file']['tmp_name'] ?? '';
                try {
                    $b = is_string($f) && is_uploaded_file($f) ? json_decode(file_get_contents($f), true) : null;
                    if (!is_array($b)) throw new InvalidArgumentException('not json');
                    // Keep a copy of what's about to be replaced.
                    if ($this->store->ids()) file_put_contents($this->store->dir . '/before-restore-' . gmdate('Ymd-His') . '.json', json_encode($this->store->backup()));
                    $n = $this->store->restore($b); $this->forgetWallets(); $this->changed(); $_SESSION['auto'] = true; $this->flash("Restored $n transactions.");
                } catch (InvalidArgumentException $e) { $this->flash('That doesn\'t look like a backup from this tracker. Nothing was changed.'); $this->go(['page' => 'settings']); return; }
                $this->go(); return;
            case 'setid':
                $ids = $this->store->get('ids', []); $a = $str('asset');
                if ($a !== '' && preg_match('/^[a-z0-9._-]{1,100}$/i', $str('cid'))) { $ids[$a] = $str('cid'); $this->store->set('ids', $ids); $this->store->run('DELETE FROM live WHERE asset = ?', [$a]); $this->store->set('liveAt', 0); }
                $this->go(['page' => 'settings']); return;
            case 'wipe':
                if ($str('confirm') === '1') { $this->store->atomic(function () { $this->store->db->exec('DELETE FROM txs; DELETE FROM live'); }); $this->forgetWallets(); $this->store->set('liveAt', 0); unset($_SESSION['undo']); $this->changed(); $this->flash('All transactions deleted.'); }
                $this->go(['page' => 'settings']); return;
        }
        $this->go();
    }

    /** The staking wallets: their settings, a sync, and your answers. */
    private function stake(string $do, callable $str): void
    {
        $all = $this->wallets(); $back = ['page' => 'wallet']; $w = $str('w');
        if ($do === 'stake-save' && $w === 'new') {
            $a = strtolower($str('address')); $k = $str('key'); $m = '';
            if (!preg_match('/^0x[0-9a-f]{40}$/', $a)) $m = 'That isn\'t an Ethereum address. It starts with 0x and has 40 more characters.';
            foreach ($all as $x) if ($x->info()['address'] === $a) $m = 'That wallet is already here.';
            if ($m === '' && $k !== '' && !Staking::validKey($k)) $m = 'That doesn\'t look like an Etherscan API key. Copy it again from your Etherscan account.';
            $name = Staking::cleanName($str('name')); if ($m === '' && $name !== '') $m = Staking::nameProblem($this->store, $name);
            if ($m !== '') { $this->flash($m . ' Nothing was added.'); $this->go($back); return; }
            $s = Staking::create($this->store); $s->setAddress($a); if ($name !== '') $s->rename($name); $saved = $k === '' || $s->saveKey($k);
            $this->flash($s->name() . ' added.' . ($saved ? '' : ' Its key couldn\'t be saved.') . ($s->ready() ? ' Press its Sync now to see what it finds.' : ' It needs an Etherscan API key.')); $this->go($back); return;
        }
        $s = $all[$w === '' ? 1 : (int)$w] ?? null;
        if (!$s) { $this->flash('That wallet is no longer here.'); $this->go($back); return; }
        if ($do === 'stake-remove') { $name = $s->name(); $this->flash($s->remove() ? $name . ' removed. The payments it added are still in your list.' : 'That wallet couldn\'t be removed.'); $this->go($back); return; }
        if ($do === 'stake-save') {
            $name = isset($_POST['name']) ? Staking::cleanName($str('name')) : $s->name(); $new = $name !== $s->name(); $was = $s->info()['address'];
            if ($new && ($m = Staking::nameProblem($this->store, $name, $s)) !== '') { $this->flash($m . ' Nothing was changed.'); $this->go($back); return; }
            if ($s->taken($str('address'))) { $this->flash('That address is already another of your wallets.'); $this->go($back); return; }
            if (!$s->setAddress($str('address'))) { $this->flash('That isn\'t an Ethereum address. It starts with 0x and has 40 more characters.'); $this->go($back); return; }
            if ($new) { $s->rename($name); $this->changed(); }
            if ($str('key') !== '' && !$s->saveKey($str('key'))) { $this->flash('That key couldn\'t be saved. Copy it again from your Etherscan account.'); $this->go($back); return; }
            if ($str('forget') === '1') $s->saveKey('');
            $only = $new && $s->info()['address'] === $was && $str('key') === '' && $str('forget') !== '1';
            $this->flash($only ? 'Saved. This wallet is now called ' . $name . '.' : 'Saved.' . ($s->ready() ? ' Press Sync now to see what it finds.' : '')); $this->go($back); return;
        }
        if ($do === 'stake-sync') {
            session_write_close(); // so other pages aren't held up meanwhile
            try { $n = $s->sync(); if ($n) $this->changed(); $new = $s->count('new'); $ask = $s->count('ask'); $msg = $n ? 'Added ' . plural($n, 'transaction', 'transactions') . '.' : ($new || $ask ? 'Synced. Have a look at what it found.' : 'Synced. Nothing new.'); }
            catch (StakingError $e) { $msg = $e->getMessage(); }
            session_start(); $_SESSION['auto'] = true; $this->flash($msg); $this->go($back); return;
        }
        if ($do === 'stake-accept') {
            // Keep a copy of the records as they were, the same way Restore does.
            if (file_put_contents($this->store->dir . '/before-staking-' . gmdate('Ymd-His') . '.json', json_encode($this->store->backup())) === false) { $this->flash('Could not save a backup first, so nothing was added.'); $this->go($back); return; }
            $n = $s->accept(array_filter(is_array($_POST['id'] ?? null) ? $_POST['id'] : [], 'is_string'));
            $this->changed(); $_SESSION['auto'] = true; $this->flash('Added ' . plural($n, 'transaction', 'transactions') . '. New income is now added by itself.'); $this->go($back); return;
        }
        $n = $str('is') === 'no' ? 0.0 : Importers::num($str('income'));
        if ($n === null || !$s->decide($str('id'), (float)$n, $str('sender') === '1')) $this->flash('Type how much of it was income, up to the amount that arrived.');
        else { if ($n > 0 && $s->info()['auto']) $this->changed(); $_SESSION['auto'] = true; $this->flash('Saved.'); }
        $this->go($back);
    }

    /** New transactions in the wallets you watch: which wallets, a look now, and your answers. */
    private function act(string $do, callable $str): void
    {
        $a = $this->activity(); $msg = 'Saved.'; $back = ['page' => 'activity'];
        if ($do === 'act-watch') {
            $day = $str('since') ?: Activity::firstDay(self::today());
            $msg = !$a->watch($str('address'), $str('name'), $day) ? 'That isn\'t an Ethereum address, or it\'s already here. Nothing was added.' : ($a->hasKey() ? 'Added. Press Check now to look for transactions.' : 'Added. It needs an Etherscan API key, from the Staking wallet page.');
        } elseif ($do === 'act-stop') { $a->stop($str('address')); $msg = 'No longer watched. What you\'ve already added stays in your list.'; }
        elseif ($do === 'act-check') {
            session_write_close(); // so other pages aren't held up meanwhile
            try { $n = $a->sync(); $msg = $n ? plural($n, 'transaction is', 'transactions are') . ' waiting for your answer.' : 'Checked. Nothing new.'; } catch (StakingError $e) { $msg = $e->getMessage(); }
            session_start();
        } elseif ($do === 'act-again') { if ($a->again($str('hash'))) { $this->changed(); $msg = 'Back in the questions. Anything it had added was taken out.'; } else $msg = 'That one is no longer here.'; }
        else {
            $n = 0; $bad = 0;
            if ($do === 'act-all') {
                // Keep a copy of the records as they were, the same way Restore does.
                if (file_put_contents($this->store->dir . '/before-activity-' . gmdate('Ymd-His') . '.json', json_encode($this->store->backup())) === false) { $this->flash('Could not save a backup first, so nothing was added.'); $this->go($back); return; }
                // Only what was on the page, and only while the suggestion is still the same.
                $was = is_array($_POST['s'] ?? null) ? $_POST['s'] : [];
                foreach (array_reverse($a->items('ask')) as $x) if ($x['suggest'] !== null && ($was[$x['hash']] ?? null) === $x['suggest']) { $r = $a->answer($x['hash'], $x['suggest']); if ($r === null) $bad++; else $n += $r; }
            } else {
                $i = $str('interest') === '' ? null : Importers::num($str('interest'));
                $r = $str('interest') !== '' && $i === null ? null : $a->answer($str('hash'), $str('answer'), $i);
                if ($r === null) $bad = 1; else $n = $r;
            }
            if ($n) { $this->changed(); $_SESSION['auto'] = true; }
            $msg = ($bad ? ($do === 'act-all' ? plural($bad, 'answer', 'answers') . ' couldn\'t be saved. ' : 'That answer couldn\'t be saved. For something taken out of DeFi, type how much of it was interest, 0 for none. ') : 'Saved. ') . ($n ? 'Added ' . plural($n, 'row', 'rows') . ' to your list.' : ($bad ? '' : 'Nothing was added to your list.'));
        }
        $this->flash(trim($msg)); $this->go($back);
    }

    private function saveTx(callable $str): void
    {
        $id = $str('id'); $old = $id !== '' ? $this->store->tx($id) : null;
        $err = function ($m) { $_SESSION['form'] = ['err' => $m, 'post' => array_filter($_POST, 'is_string')]; $this->go(['page' => 'edit'] + ($_POST['id'] ? ['id' => $_POST['id']] : [])); };
        if ($id !== '' && !$old) { $this->flash('That transaction no longer exists.'); $this->go(['page' => 'transactions']); return; }
        $t = $old ?: ['id' => 'manual:' . bin2hex(random_bytes(8)), 'source' => 'manual'];
        if (!isset(TYPES[$str('type')])) { $err('Pick a type.'); return; }
        $t['type'] = $str('type');
        $date = Importers::parseDate($str('date')); if (!$date) { $err('Pick a date.'); return; }
        if (!$old || substr($old['date'], 0, 16) !== substr($date, 0, 16)) $t['date'] = $date;
        foreach (['outQty', 'inQty', 'feeQty', 'valueGbp', 'feeGbp'] as $k) {
            $raw = $str($k); $n = Importers::num($raw); unset($t[$k]);
            if ($raw === '') continue;
            if ($n === null || $n < 0) { $err("\"$raw\" isn't a valid amount."); return; }
            $t[$k] = $n;
        }
        foreach (['in', 'out', 'fee'] as $s) {
            $a = strtoupper($str($s . 'Asset')); unset($t[$s . 'Asset']);
            if (empty($t[$s . 'Qty'])) { unset($t[$s . 'Qty']); continue; }
            if ($a === '') { $err('Each amount needs a coin or currency.'); return; }
            $t[$s . 'Asset'] = $a;
        }
        $in = isset($t['inAsset']); $out = isset($t['outAsset']); $ty = $t['type'];
        if ($ty === 'trade' && !($in && $out)) { $err('A trade needs both what you gave and what you got.'); return; }
        if (in_array($ty, ['income', 'gift_in', 'cashback'], true) && (!$in || $out)) { $err('Fill in only what you got for this type.'); return; }
        if ($ty === 'lost' || $ty === 'cashback') $t['valueGbp'] = $t['valueGbp'] ?? 0.0;
        if (in_array($ty, ['spend', 'gift_out', 'lost', 'unclaimed'], true) && (!$out || $in)) { $err('Fill in only what you gave for this type.'); return; }
        if (!$in && !$out) { $err('Add an amount.'); return; }
        // An imported value no longer applies once the amounts change.
        if ($old) {
            foreach (['type', 'inQty', 'outQty', 'inAsset', 'outAsset'] as $k) if (($t[$k] ?? null) != ($old[$k] ?? null)) unset($t['valueFx']);
            foreach (['feeQty', 'feeAsset'] as $k) if (($t[$k] ?? null) != ($old[$k] ?? null)) unset($t['feeFx']);
        }
        $t['reviewed'] = $str('reviewed') === '1' && $ty === 'transfer'; $t['wallet'] = $str('wallet'); $t['note'] = $str('note');
        $this->store->put($t); $this->changed(); $_SESSION['auto'] = true;
        $this->flash('Saved.'); $this->go(['page' => 'transactions']);
    }

    private function upload(): void
    {
        $f = $_FILES['file'] ?? null;
        if (!$f || !is_string($f['tmp_name']) || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || $f['size'] > 10e6) { $this->flash('That file could not be read. CSV files up to 10 MB work.'); $this->go(['page' => 'import']); return; }
        $rows = Importers::parseCSV(file_get_contents($f['tmp_name']));
        if (count($rows) < 2) { $this->flash('That file has no rows in it.'); $this->go(['page' => 'import']); return; }
        $kind = Importers::detect($rows); $h = 0;
        if (($_POST['from'] ?? '') === 'cryptocom' && $kind !== 'cryptocom') { $this->flash('That isn\'t a Crypto.com App export, so nothing was imported. In the app, open Accounts, History, Export, then choose Token Wallet.'); $this->go(['page' => 'transactions']); return; }
        if (($_POST['from'] ?? '') === 'coinbase' && $kind !== 'coinbase') { $this->flash('That isn\'t a Coinbase statement, so nothing was imported. On Coinbase, open Statements and download your transactions as a CSV.'); $this->go(['page' => 'transactions']); return; }
        if ($kind === 'cryptocom') while (!CryptoCom::is($rows[$h])) $h++;
        else foreach ($rows as $i => $r) if (count(array_filter($r, 'strlen')) >= 3) { $h = $i; break; }
        $_SESSION['import'] = ['kind' => $kind, 'rows' => $rows, 'name' => basename($f['name']), 'h' => $h, 'mapped' => $kind !== 'mapped', 'map' => $kind === 'mapped' ? Importers::guessMapping($rows[$h]) : [],
            'opts' => ['order' => 'dmy', 'zone' => 'utc', 'wallet' => pathinfo($f['name'], PATHINFO_FILENAME)]];
        $this->go(['page' => 'import']);
    }
    /** Reads the uploaded file with the current column choices, and picks out what isn't already stored. */
    public function preview(): array
    {
        $p = $_SESSION['import']; $k = $p['kind'];
        if ($k === 'cryptocom') { $res = CryptoCom::read($p['rows'], $p['h'], ($p['opts']['kinds'] ?? []) + $this->store->get('cdcKinds', []), $this->store->txs()); $res['fresh'] = $res['txs']; return $res; }
        if ($k === 'coinbase') { $res = Coinbase::read($p['rows'], $this->store->txs()); $res['fresh'] = $res['txs']; return $res; }
        $res = $k === 'mapped' ? Importers::mapped($p['rows'], $p['h'], $p['map'], $p['opts']) : Importers::$k($p['rows'], $p['opts']);
        $have = $this->store->ids();
        $res['fresh'] = array_values(array_filter($res['txs'], function ($t) use ($have) { return !isset($have[$t['id']]); }));
        return $res;
    }
    private function import(string $do, callable $str): void
    {
        $p = $_SESSION['import'] ?? null;
        if (!$p || $do === 'cancel-import') { unset($_SESSION['import']); $this->go(['page' => 'import']); return; }
        if ($do === 'on-top') $_SESSION['import']['opts']['onTop'] = $str('onTop');
        elseif ($do === 'cdc-kinds') {
            foreach (is_array($_POST['kind'] ?? null) ? $_POST['kind'] : [] as $k => $v) if (is_string($v) && isset(CryptoCom::CHOICES[$v])) $_SESSION['import']['opts']['kinds'][(string)$k] = $v;
        } elseif ($do === 'remap') $_SESSION['import']['mapped'] = false;
        elseif ($do === 'map') {
            $map = [];
            foreach (Importers::FIELDS as $k => $_) if (ctype_digit($str('map_' . $k)) && (int)$str('map_' . $k) < count($p['rows'][$p['h']])) $map[$k] = (int)$str('map_' . $k);
            $_SESSION['import']['map'] = $map; $_SESSION['import']['mapped'] = true;
            $_SESSION['import']['opts'] = ['order' => $str('order') === 'mdy' ? 'mdy' : 'dmy', 'zone' => $str('zone') === 'london' ? 'london' : 'utc', 'wallet' => $str('wallet')];
        } elseif ($do === 'commit') {
            $res = $this->preview(); $fresh = $res['fresh'];
            if ($p['kind'] === 'cryptocom' || $p['kind'] === 'coinbase') {
                $pick = is_array($_POST['pick'] ?? null) ? $_POST['pick'] : [];
                foreach ($res['check'] as $c) if (in_array($c['tx']['id'], $pick, true)) $fresh[] = $c['tx'];
                if (!empty($p['opts']['kinds'])) $this->store->set('cdcKinds', $p['opts']['kinds'] + $this->store->get('cdcKinds', []));
                // Keep a copy of the records as they were, the same way Restore does.
                if ($fresh && file_put_contents($this->store->dir . '/before-' . $p['kind'] . '-import-' . gmdate('Ymd-His') . '.json', json_encode($this->store->backup())) === false) { $this->flash('Could not save a backup first, so nothing was imported.'); $this->go(['page' => 'import']); return; }
            }
            $this->store->atomic(function () use ($fresh) { foreach ($fresh as $t) $this->store->put($t); });
            unset($_SESSION['import']); $this->changed(); $_SESSION['auto'] = true;
            $this->flash('Imported ' . plural(count($fresh), 'transaction', 'transactions') . '.'); $this->go(); return;
        }
        $this->go(['page' => 'import']);
    }

    /** One slice of price work. The page keeps calling until done is true. */
    private function sync(string $kind, bool $first): void
    {
        session_write_close(); // so other pages aren't held up meanwhile
        header('Content-Type: application/json');
        if ($this->demo) { echo json_encode(['done' => true, 'error' => 'The sample uses made-up prices.']); return; }
        if ($kind === 'history' && $first) $this->store->set('historyAt', time());
        $p = new Prices($this->store); $msg = 'Updating prices…';
        try {
            if ($first) $p->dropProvisional();
            $this->load();
            if ($kind === 'live') $p->live(array_map('strval', array_keys($this->r['holdings'])));
            elseif ($kind === 'days') $this->recentDays($p);
            elseif ($kind === 'chart') {
                $now = self::today(); $missing = [];
                foreach ($this->r['timeline'] as $a => $tl) {
                    $msg = "Loading history for {$a}…"; $days = []; $held = false; $i = 0;
                    for ($d = $tl[0]['day']; $d <= $now; $d = Engine::addDays($d, 1)) {
                        while ($i < count($tl) && $tl[$i]['day'] <= $d) $held = $tl[$i++]['qty'] > 0;
                        if ($held && $this->chartPriceOn((string)$a, $d) === null) $days[] = $d;
                    }
                    if ($days) { $missing[$a] = $days; $p->history((string)$a, $days, true); }
                }
                foreach ($missing as $a => $days) { $msg = "Loading history for {$a}…"; $p->chartHistory((string)$a, $days); }
                $this->load(); $this->recentDays($p);
            } else {
                // Ask for the first price that could settle each value, then the next one for whatever is left.
                for ($round = 0; $round < 3 && $this->r['needs']; $round++) {
                    $want = [];
                    foreach ($this->r['needs'] as $n) if (isset($n['assets'][$round])) $want[$n['assets'][$round]][] = $n['day'];
                    foreach ($want as $a => $days) { $msg = "Looking up past prices for {$a}…"; $p->history((string)$a, $days); }
                    $this->load();
                }
            }
            $out = ['done' => true, 'left' => $kind === 'history' ? count($this->r['needs']) : 0];
            if ($kind === 'live') { $this->load(); $out['ticker'] = view_ticker($this); }
            echo json_encode($out);
        } catch (Paused $e) { if ($kind === 'days' && $e->wait) echo json_encode(['done' => true]); else echo json_encode(['done' => false, 'wait' => $e->wait, 'msg' => $msg]); }
        catch (PriceError $e) { echo json_encode(['done' => true] + ($kind === 'days' ? [] : ['error' => $e->getMessage()])); }
    }
    /** The last month's closes for the coins held, so a zoomed chart has a real price for each day. They go with the chart-only prices, never the ones used for tax. */
    private function recentDays(Prices $p): void
    {
        $now = self::today(); $from = Engine::addDays($now, -31);
        foreach ($this->r['timeline'] as $a => $tl) {
            $days = []; $held = false; $i = 0;
            for ($d = $from; $d < $now; $d = Engine::addDays($d, 1)) {
                while ($i < count($tl) && $tl[$i]['day'] <= $d) $held = $tl[$i++]['qty'] > 0;
                if ($held && $this->chartPriceOn((string)$a, $d, 0) === null) $days[] = $d;
            }
            if ($days) $p->chartHistory((string)$a, $days);
        }
    }

    private function exportTx(): void
    {
        $rows = [['Date', 'Type', 'Received Amount', 'Received Asset', 'Sent Amount', 'Sent Asset', 'Fee Amount', 'Fee Asset', 'Value GBP', 'Wallet', 'Note']];
        foreach ($this->txs as $t) {
            $cash = ($t['inAsset'] ?? '') === 'GBP' || ($t['outAsset'] ?? '') === 'GBP' || $t['type'] === 'transfer';
            $rows[] = [$t['date'], $t['type'], $t['inQty'] ?? '', $t['inAsset'] ?? '', $t['outQty'] ?? '', $t['outAsset'] ?? '', $t['feeQty'] ?? '', $t['feeAsset'] ?? '', $t['valueGbp'] ?? ($cash ? '' : Engine::valueOf($t, [$this, 'priceOn'])), $t['wallet'] ?? '', $t['note'] ?? ''];
        }
        send_csv('transactions-' . self::today() . '.csv', $rows);
    }
    private function exportTax(int $y): void
    {
        $s = Engine::yearSummary($this->r, $y, $this->band()); $n = function ($v) { return round($v, 2); };
        $rows = [['Date', 'Coin', 'Amount', 'Proceeds GBP', 'Cost GBP', 'Fees GBP', 'Gain GBP', 'Matching']];
        foreach ($s['disposals'] as $d) $rows[] = [$d['day'], $d['asset'], $d['qty'], $n($d['proceeds']), $n($d['cost']), $n($d['fees']), $n($d['gain']), implode('; ', array_map(function ($m) { return RULES[$m['rule']] . ' ' . qty($m['qty']); }, $d['matches']))];
        array_push($rows, [], ['Disposals', $s['count']], ['Proceeds', $n($s['proceeds'])], ['Allowable costs', $n($s['costs'])], ['Gains', $n($s['gains'])], ['Losses', $n($s['losses'])], ['Net', $n($s['net'])], ['Allowance', $s['aea']], ['Taxable', $n($s['taxable'])], ['Income from rewards', $n($s['income'])]);
        send_csv("crypto-gains-$y-" . ($y + 1) . '.csv', $rows);
    }
}
