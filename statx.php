<?php
declare(strict_types=1);

// Same-origin image proxy for KOVO player photos and team emblems (Canvas PNG export).
if (isset($_GET['photo']) || isset($_GET['emblem'])) {
    if (isset($_GET['photo'])) {
        $code = (string)$_GET['photo'];
        if (!preg_match('/^\d{7}$/', $code)) {
            http_response_code(400);
            exit('Invalid player code');
        }
        $assetUrl = 'https://cdn.kovo.co.kr/kovo-prod/player/webp/' . $code . '.webp';
        $contentType = 'image/webp';
    } else {
        $assetUrl = trim((string)$_GET['emblem']);
        if (str_starts_with($assetUrl, '//')) {
            $assetUrl = 'https:' . $assetUrl;
        } elseif (str_starts_with($assetUrl, '/')) {
            $assetUrl = 'https://cdn.kovo.co.kr' . $assetUrl;
        } elseif (str_starts_with($assetUrl, 'http://')) {
            $assetUrl = 'https://' . substr($assetUrl, 7);
        }
        $parts = parse_url($assetUrl);
        $host = strtolower((string)($parts['host'] ?? ''));
        $path = (string)($parts['path'] ?? '');
        $isKovoHost = $host === 'kovo.co.kr' || str_ends_with($host, '.kovo.co.kr');
        if (($parts['scheme'] ?? '') !== 'https'
            || !$isKovoHost
            || $path === ''
            || isset($parts['user']) || isset($parts['pass'])) {
            http_response_code(400);
            exit('Invalid team emblem URL');
        }
        $contentType = 'application/octet-stream';
    }

    $assetCh = curl_init($assetUrl);
    curl_setopt_array($assetCh, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Accept: image/*', 'User-Agent: Mozilla/5.0'],
    ]);
    $assetData = curl_exec($assetCh);
    $assetStatus = (int)curl_getinfo($assetCh, CURLINFO_HTTP_CODE);
    $upstreamType = (string)curl_getinfo($assetCh, CURLINFO_CONTENT_TYPE);
    curl_close($assetCh);

    if ($assetData === false || $assetStatus < 200 || $assetStatus >= 300) {
        http_response_code(404);
        exit('KOVO image not found');
    }
    if (isset($_GET['emblem']) && str_starts_with(strtolower($upstreamType), 'image/')) {
        $contentType = trim(explode(';', $upstreamType)[0]);
    }
    header('Content-Type: ' . $contentType);
    header('Cache-Control: public, max-age=86400');
    header('Content-Length: ' . strlen($assetData));
    echo $assetData;
    exit;
}

/*
 * KOVO match statistics
 * Usage: stat.php?id=3
 */

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1 || $id > 10000) {
    http_response_code(400);
    exit('ID pertandingan tidak valid. Contoh: stat.php?id=3');
}

$apiUrl = 'https://user-api.kovo.co.kr/stat/game-schedule/' . $id
        . '?gcode=001&seasonCode=023';

$ch = curl_init($apiUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 25,
    CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'User-Agent: Mozilla/5.0'
    ],
    CURLOPT_ENCODING => '',
]);
$raw = curl_exec($ch);
$curlError = curl_error($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($raw === false || $status < 200 || $status >= 300) {
    http_response_code(502);
    exit('Gagal mengambil data KOVO. HTTP ' . $status . ' ' . htmlspecialchars($curlError, ENT_QUOTES, 'UTF-8'));
}

$data = json_decode($raw, true);
if (!is_array($data) || ($data['result']['status'] ?? 0) != 200 || !isset($data['payload']['game'])) {
    http_response_code(502);
    exit('Respons API KOVO tidak sesuai format yang diharapkan.');
}

$p = $data['payload'];
$game = $p['game'];
$players = $p['player'] ?? [];
$teams = $p['team'] ?? [];
$ranking = $p['ranking'] ?? [];

function h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function n($value, int $decimals = 0): string {
    if ($value === null || $value === '') return '0';
    return number_format((float)$value, $decimals, '.', ',');
}
function pct($value): string {
    return n($value, 2) . '%';
}

function calculatePlayerAge(array $pl, string $gameDate = ''): string {
    if (!empty($pl['age']) && is_numeric($pl['age'])) {
        return (string)(int)$pl['age'];
    }
    $birth = trim((string)($pl['birth'] ?? $pl['birthday'] ?? $pl['birthDate'] ?? ''));
    if ($birth === '') return '';
    try {
        $dob = new DateTime(preg_replace('/[^0-9\-]/', '', str_replace(['.', '/'], '-', $birth)));
        $ref = $gameDate !== ''
            ? new DateTime(preg_replace('/[^0-9\-]/', '', str_replace(['.', '/'], '-', $gameDate)))
            : new DateTime('today');
        return (string)$dob->diff($ref)->y;
    } catch (Throwable $e) {
        return '';
    }
}

function playerDataAttr(array $pl, array $game = []): string {
    $tcode = (string)($pl['tcode'] ?? '');
    $hcode = (string)($game['hcode'] ?? '');
    $acode = (string)($game['acode'] ?? '');
    $emblem = '';
    if ($tcode !== '' && $tcode === $hcode) {
        $emblem = (string)($game['homeEmblemUrl'] ?? '');
    } elseif ($tcode !== '' && $tcode === $acode) {
        $emblem = (string)($game['awayEmblemUrl'] ?? '');
    }

    $fields = [
        'pcode', 'pname', 'tsname', 'tcode', 'position', 'height',
        'bnum', 'backNo', 'backno', 'pnum', 'uniformNo',
        'point', 'att', 'ats', 'atsp', 'bas', 'bt', 'bs',
        'st', 'ss', 'dt', 'ds', 'rt', 'rs', 'err',
        'sett', 'sets', 'setf', 'sete', 'setsp', 'setgp',
        'bks', 'backAts'
    ];
    $data = [];
    foreach ($fields as $field) {
        $data[$field] = $pl[$field] ?? '';
    }
    $data['jersey'] = (string)($pl['bnum'] ?? $pl['backNo'] ?? $pl['backno'] ?? $pl['pnum'] ?? $pl['uniformNo'] ?? '');
    $data['age'] = calculatePlayerAge($pl, (string)($game['gdate'] ?? ''));
    $data['emblem'] = $emblem;

    return htmlspecialchars(
        (string)json_encode($data, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}
function teamName(array $team): string {
    return (string)($team['tsname'] ?? $team['tname'] ?? $team['tcode'] ?? 'Team');
}
function teamComparisonDataAttr(array $home, array $away, array $game): string {
    $homeLogo = (string)($game['homeEmblemUrl'] ?? '');
    $awayLogo = (string)($game['awayEmblemUrl'] ?? '');
    $scoreParts = preg_split('/\s*:\s*/', (string)($game['score'] ?? '0 : 0')) ?: ['0', '0'];

    $pack = static function(array $team, string $logo, $sets): array {
        return [
            'logo' => $logo,
            'sets' => $sets,
            'point' => $team['point'] ?? 0,
            'att' => $team['att'] ?? 0,
            'ats' => $team['ats'] ?? 0,
            'atsp' => $team['atsp'] ?? 0,
            'bs' => $team['bs'] ?? 0,
            'ss' => $team['ss'] ?? 0,
            'ds' => $team['ds'] ?? 0,
            'rs' => $team['rs'] ?? 0,
            'err' => $team['err'] ?? 0,
        ];
    };

    $data = [
        'home' => $pack($home, $homeLogo, $scoreParts[0] ?? '0'),
        'away' => $pack($away, $awayLogo, $scoreParts[1] ?? '0'),
    ];
    return htmlspecialchars(
        (string)json_encode($data, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}
function positionName(string $pos): string {
    $names = ['OH'=>'OH', 'OP'=>'OP', 'MB'=>'MB', 'S'=>'S', 'L'=>'L', 'Ca'=>'Ca'];
    return $names[$pos] ?? $pos;
}
function playersForTeam(array $players, string $teamCode): array {
    return array_values(array_filter($players, fn($pl) => (string)($pl['tcode'] ?? '') === $teamCode));
}
function renderPlayerTable(array $list, array $game, string $side): void {
    ?>
    <div class="table-wrap">
      <table class="stats">
        <thead>
          <tr>
            <th rowspan="2" class="player">Player</th>
            <th rowspan="2">No</th>
            <th rowspan="2">Pos</th>
            <th rowspan="2">Pnt</th>
            <th colspan="6">Attack</th>
            <th colspan="4">Blocking</th>
            <th colspan="3">Serve</th>
            <th colspan="5">Dig</th>
            <th colspan="5">Receive</th>
            <th colspan="6">Set</th>
            <th rowspan="2">Error</th>
          </tr>
          <tr>
            <th>t</th><th>s</th><th>f</th><th>e</th><th>eff%</th><th>bas</th>
            <th>t</th><th>s</th><th>f</th><th>e</th>
            <th>t</th><th>s</th><th>e</th>
            <th>t</th><th>s</th><th>f</th><th>e</th><th>eff%</th>
            <th>t</th><th>s</th><th>f</th><th>e</th><th>eff%</th>
            <th>t</th><th>s</th><th>f</th><th>e</th><th>sp</th><th>gp</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($list as $idx => $pl):
            $attr = playerDataAttr($pl, $game);
            $uid = $side . '-' . ($pl['pcode'] ?? $idx) . '-' . $idx;
            $backNum = $pl['bnum'] ?? $pl['backNo'] ?? $pl['backno'] ?? '';
            $posRaw = strtoupper(trim((string)($pl['position'] ?? '')));
            $atkFailClass = in_array($posRaw, ['OP', 'OH', 'MB'], true) ? ' class="cell-red"' : '';

            $dt = (float)($pl['dt'] ?? 0);
            $ds = (float)($pl['ds'] ?? 0);
            $digEff = $dt > 0 ? ($ds / $dt) * 100 : 0;

            $rt = (float)($pl['rt'] ?? 0);
            $rs = (float)($pl['rs'] ?? 0);
            $rcvEff = $rt > 0 ? ($rs / $rt) * 100 : 0;
        ?>
          <tr>
            <td class="player">
              <div class="player-cell">
                <input type="checkbox" class="compare-check" data-uid="<?= h($uid) ?>" data-player="<?= $attr ?>" aria-label="Pilih <?= h($pl['pname'] ?? '') ?> untuk compare">
                <button type="button" class="player-link" data-player="<?= $attr ?>"><?= h($pl['pname'] ?? '') ?></button>
              </div>
            </td>
            <td><?= h($backNum) ?></td>
            <td><?= h(positionName((string)($pl['position'] ?? ''))) ?></td>
            <td><?= n($pl['point'] ?? 0) ?></td>
            <td><?= n($pl['att'] ?? 0) ?></td>
            <td><b><?= n($pl['ats'] ?? 0) ?></b></td>
            <td<?= $atkFailClass ?>><?= n($pl['atf'] ?? 0) ?></td>
            <td><?= n($pl['ate'] ?? 0) ?></td>
            <td><?= n($pl['atsp'] ?? 0, 2) ?></td>
            <td><?= n($pl['bas'] ?? 0) ?></td>
            <td><?= n($pl['bt'] ?? 0) ?></td>
            <td><b><?= n($pl['bs'] ?? 0) ?></b></td>
            <td><?= n($pl['bf'] ?? 0) ?></td>
            <td><?= n($pl['blke'] ?? 0) ?></td>
            <td><?= n($pl['st'] ?? 0) ?></td>
            <td><b><?= n($pl['ss'] ?? 0) ?></b></td>
            <td><?= n($pl['sf'] ?? 0) ?></td>
            <td><?= n($pl['dt'] ?? 0) ?></td>
            <td><?= n($pl['ds'] ?? 0) ?></td>
            <td><?= n($pl['df'] ?? 0) ?></td>
            <td><?= n($pl['de'] ?? 0) ?></td>
            <td><?= n($digEff, 2) ?></td>
            <td><?= n($pl['rt'] ?? 0) ?></td>
            <td><?= n($pl['rs'] ?? 0) ?></td>
            <td><?= n($pl['rf'] ?? 0) ?></td>
            <td><?= n($pl['terr'] ?? 0) ?></td>
            <td><?= n($rcvEff, 2) ?></td>
            <td><?= n($pl['sett'] ?? 0) ?></td>
            <td><?= n($pl['sets'] ?? 0) ?></td>
            <td><?= n($pl['setf'] ?? 0) ?></td>
            <td><?= n($pl['sete'] ?? 0) ?></td>
            <td><?= n($pl['setsp'] ?? 0, 2) ?></td>
            <td><?= n($pl['setgp'] ?? 0, 2) ?></td>
            <td class="cell-red"><?= n($pl['err'] ?? 0) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
}
function renderTeamSummary(array $team, array $game, array $homePlayers, array $awayPlayers): void {
    $homeCode = (string)($game['hcode'] ?? '');
    $awayCode = (string)($game['acode'] ?? '');
    $home = [];
    $away = [];
    foreach ($team as $t) {
        if ((string)($t['tcode'] ?? '') === $homeCode) $home = $t;
        if ((string)($t['tcode'] ?? '') === $awayCode) $away = $t;
    }
    $comparison = teamComparisonDataAttr($home, $away, $game);
    ?>
    <div class="table-wrap">
      <table class="summary">
        <thead><tr>
          <th>Team</th><th>Points</th><th>Attack attempts</th><th>Attack success</th>
          <th>Attack %</th><th>Blocks</th><th>Serve aces</th><th>Digs</th>
          <th>Receives</th><th>Errors</th>
        </tr></thead>
        <tbody>
        <?php foreach ($team as $t): ?>
          <tr>
            <td class="player"><button type="button" class="team-link" data-team="<?= $comparison ?>"><?= h(teamName($t)) ?></button></td>
            <td><?= n($t['point'] ?? 0) ?></td>
            <td><?= n($t['att'] ?? 0) ?></td>
            <td><?= n($t['ats'] ?? 0) ?></td>
            <td><?= pct($t['atsp'] ?? 0) ?></td>
            <td><?= n($t['bs'] ?? 0) ?></td>
            <td><?= n($t['ss'] ?? 0) ?></td>
            <td><?= n($t['ds'] ?? 0) ?></td>
            <td><?= n($t['rs'] ?? 0) ?></td>
            <td><?= n($t['err'] ?? 0) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
}

$homeCode = (string)($game['hcode'] ?? '');
$awayCode = (string)($game['acode'] ?? '');
$homePlayers = playersForTeam($players, $homeCode);
$awayPlayers = playersForTeam($players, $awayCode);
$homeTeamStats = array_values(array_filter($teams, fn($t) => (string)($t['tcode'] ?? '') === $homeCode));
$awayTeamStats = array_values(array_filter($teams, fn($t) => (string)($t['tcode'] ?? '') === $awayCode));

$topScorers = $players;
usort($topScorers, fn($a, $b) => (int)($b['point'] ?? 0) <=> (int)($a['point'] ?? 0));
$topScorers = array_slice(array_filter($topScorers, fn($pl) => (int)($pl['point'] ?? 0) > 0), 0, 3);

function buildWaTeamLine(string $name, array $teamStats, array $teamPlayers): array {
    $stats = $teamStats[0] ?? [];
    usort($teamPlayers, fn($a, $b) => (int)($b['point'] ?? 0) <=> (int)($a['point'] ?? 0));
    $top = array_slice(array_values(array_filter(
        $teamPlayers,
        fn($pl) => (int)($pl['point'] ?? 0) > 0
    )), 0, 3);

    $topText = [];
    foreach ($top as $pl) {
        $topText[] = (string)($pl['pname'] ?? 'Unknown') . ' (' . (int)($pl['point'] ?? 0) . ' [' . ($pl['atsp'] ?? 0). '%])';
    }

    return [
        $name . ': Att (Pnt): ' . (int)($stats['ats'] ?? 0)
        . ', Blk: ' . (int)($stats['bs'] ?? 0)
        . ', Ace: ' . (int)($stats['ss'] ?? 0)
        . ', Err: ' . (int)($stats['err'] ?? 0),
        'Top 3 Pemain: ' . ($topText ? implode(' / ', $topText) : '-')
    ];
}

$homeSummary = buildWaTeamLine(
    (string)($game['hsname'] ?? $game['hname'] ?? 'HOME'),
    $homeTeamStats,
    $homePlayers
);
$awaySummary = buildWaTeamLine(
    (string)($game['asname'] ?? $game['aname'] ?? 'AWAY'),
    $awayTeamStats,
    $awayPlayers
);
$waSummary = $homeSummary[0] . "\n" . $homeSummary[1]
    . "\n\n" . $awaySummary[0] . "\n" . $awaySummary[1];

$homeSets = [];
$awaySets = [];
for ($i = 1; $i <= 5; $i++) {
    $homeSets[] = (int)($game['hs' . $i . 'point'] ?? 0);
    $awaySets[] = (int)($game['as' . $i . 'point'] ?? 0);
}

$matchTitle = trim((string)($game['hsname'] ?? $game['hname'] ?? 'HOME'))
. ' VS '
. trim((string)($game['asname'] ?? $game['aname'] ?? 'AWAY'));
$matchDateRaw = (string)($game['gdate'] ?? '');
$matchDateFormatted = $matchDateRaw;
if ($matchDateRaw !== '') {
    try {
        $dt = new DateTime(str_replace(['.', '/'], '-', $matchDateRaw));
        $matchDateFormatted = $dt->format('d F Y');
    } catch (Throwable $e) {
        $matchDateFormatted = $matchDateRaw;
    }
}
$matchMetaJson = json_encode([
    'title' => strtoupper($matchTitle),
    'date' => $matchDateFormatted,
    'homeLogo' => (string)($game['homeEmblemUrl'] ?? ''),
    'awayLogo' => (string)($game['awayEmblemUrl'] ?? ''),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>KOVO Match Statistics — <?= h($game['gnum'] ?? $id) ?></title>
<style>
:root{color-scheme:light;--line:#171717;--head:#d4d4d4;--total:#ffdede;--muted:#666;--bg:#f5f6f8}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);font:14px/1.45 Arial,Helvetica,sans-serif;color:#171717}
main{max-width:1500px;margin:24px auto;padding:0 12px}
h1{font-size:24px;margin:0 0 6px}
h2{font-size:19px;margin:24px 0 10px}
h3{font-size:16px;margin:20px 0 8px}
.muted{color:var(--muted)}
.score-card{background:#fff;border:1px solid #ddd;border-radius:12px;padding:18px;margin:16px 0 24px}
.teams{display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:14px;text-align:center}
.team-name{font-size:18px;font-weight:700}
.score{font-size:30px;font-weight:800;white-space:nowrap}
.meta{display:flex;gap:8px 18px;flex-wrap:wrap;margin-top:16px;color:#555;font-size:13px}
.sets{display:flex;justify-content:center;gap:10px;margin-top:10px;font-variant-numeric:tabular-nums}
.sets span{background:#f1f1f1;padding:5px 9px;border-radius:5px}
.table-wrap{width:100%;overflow-x:auto;background:#fff;margin-bottom:12px;border:1px solid var(--line)}
table{border-collapse:collapse;width:100%;background:#fff}
table.stats{min-width:1380px;font-size:13px}
table.summary{min-width:760px;font-size:13px}
th,td{border:1px solid var(--line);padding:6px 7px;text-align:center;white-space:nowrap}
thead th{background:var(--head);font-weight:700}
thead th.player{background:#fff}
td.player,th.player{text-align:left;min-width:75px}
table.stats td.player{min-width:125px}
tbody tr:hover{background:#f7faff}
td.cell-red,tbody tr:hover td.cell-red{background:#fee2e2;color:#991b1b;font-weight:700}
.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px}
.card{background:#fff;border:1px solid #ddd;border-radius:9px;padding:12px}
.card strong{display:block;font-size:14px}
.card .points{font-size:24px;font-weight:800;margin:5px 0}
.badge{display:inline-block;background:#eee;border-radius:5px;padding:2px 6px;font-size:11px}
footer{color:#777;font-size:13px;padding:18px 0}

/* Compare Controls */
.compare-toolbar{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin:22px 0 6px}
.compare-toolbar h2{margin:0}
.compare-controls{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.btn-compare{border:1px solid #045b99;background:#045b99;color:#fff;border-radius:8px;padding:8px 14px;font-size:13px;font-weight:700;cursor:pointer}
.btn-compare.active{background:#475569;border-color:#475569}
.btn-lets-compare{display:none;border:0;background:#147d4a;color:#fff;border-radius:8px;padding:8px 16px;font-size:13px;font-weight:700;cursor:pointer;box-shadow:0 3px 10px rgba(20,125,74,.28)}
.btn-lets-compare.visible{display:inline-flex;align-items:center;gap:6px}
.compare-hint{font-size:12px;color:#555;display:none}
.compare-hint.visible{display:inline}

.player-cell{display:flex;align-items:center;gap:7px}
.compare-check{display:none;width:16px;height:16px;margin:0;cursor:pointer;accent-color:#045b99;flex:0 0 auto}
body.compare-mode .compare-check{display:inline-block}
.compare-check:disabled{cursor:not-allowed;opacity:.45}

.floating-compare{position:fixed;bottom:16px;left:50%;transform:translateX(-50%);z-index:9000;display:none;align-items:center;gap:10px;background:#0f172a;color:#fff;padding:10px 16px;border-radius:999px;box-shadow:0 10px 28px rgba(0,0,0,.32);font-size:13px;max-width:94vw}
.floating-compare.visible{display:flex}
.floating-compare span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.floating-compare button{border:0;background:#22c55e;color:#052e16;font-weight:800;padding:7px 14px;border-radius:999px;cursor:pointer;white-space:nowrap}

.player-link,.team-link{border:0;background:none;padding:0;color:#174ea6;font:inherit;text-align:left;cursor:pointer}
.player-link:hover,.team-link:hover{text-decoration:underline;color:#0b2f70}
.player-modal{display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,.68);align-items:center;justify-content:center;padding:7px}
.player-modal.open{display:flex}
.player-modal-box{width:min(520px,100%);max-height:96vh;overflow:auto;background:#fff;border:1px solid #ddd;border-radius:13px;padding:9px;box-shadow:0 18px 60px rgba(0,0,0,.28)}
.player-modal-top{display:flex;justify-content:space-between;align-items:center;gap:8px;color:#222;margin-bottom:8px;font-size:15px}
.player-modal-actions{display:flex;gap:6px;flex-wrap:wrap}
.player-modal-actions button{border:1px solid #ddd;border-radius:7px;padding:9px 10px;font-size:13px;font-weight:700;cursor:pointer;background:#f7f7f7;color:#222}
#downloadPlayerCard{background:#222;color:#fff;border-color:#222}
#playerCanvas{display:block;width:100%;height:auto;border-radius:7px;background:#fff}

@media(max-width:600px){main{margin:14px auto;padding:0 8px}h1{font-size:20px}.team-name{font-size:14px}.score{font-size:24px}.score-card{padding:12px}.meta{gap:6px 12px}}
</style>
</head>
<body>
<main>
  <header>
    <h1>🏐 KOVO Match Statistics</h1>
    <div class="muted">Season <?= h($game['seasonName'] ?? 'KOVO') ?> · Match ID <?= h($id) ?></div>
  </header>

  <section class="score-card">
    <div class="teams">
      <div>
        <?php if (!empty($game['homeEmblemUrl'])): ?><img src="<?= h($game['homeEmblemUrl']) ?>" alt="" style="height:42px;max-width:90px;object-fit:contain"><br><?php endif; ?>
        <div class="team-name"><?= h($game['hname'] ?? $game['hsname'] ?? 'Home') ?></div>
        <div class="muted"><?= h($game['hsname'] ?? '') ?></div>
      </div>
      <div>
        <div class="score"><?= h($game['hspoint'] ?? 0) ?> : <?= h($game['aspoint'] ?? 0) ?></div>
        <div class="badge"><?= h($game['score'] ?? '') ?></div>
      </div>
      <div>
        <?php if (!empty($game['awayEmblemUrl'])): ?><img src="<?= h($game['awayEmblemUrl']) ?>" alt="" style="height:42px;max-width:90px;object-fit:contain"><br><?php endif; ?>
        <div class="team-name"><?= h($game['aname'] ?? $game['asname'] ?? 'Away') ?></div>
        <div class="muted"><?= h($game['asname'] ?? '') ?></div>
      </div>
    </div>
    <div class="sets">
      <?php for ($i=0;$i<5;$i++): if ($homeSets[$i] || $awaySets[$i]): ?>
        <span>Set <?= $i+1 ?>: <b><?= $homeSets[$i] ?>–<?= $awaySets[$i] ?></b></span>
      <?php endif; endfor; ?>
    </div>
    <div class="meta">
      <span>📅 <?= h($game['gdate'] ?? '') ?></span>
      <span>🕒 <?= h($game['gstime'] ?? '') ?>–<?= h($game['getime'] ?? '') ?></span>
      <span>📍 <?= h(($game['place'] ?? '') . ', ' . ($game['city'] ?? '')) ?></span>
      <span>👥 <?= n($game['spectators'] ?? 0) ?> spectators</span>
      <span>⏱ <?= h($game['sptime'] ?? '') ?></span>
      <?php if (!empty($game['gtv'])): ?><span>📺 <?= h($game['gtv']) ?></span><?php endif; ?>
    </div>
  </section>

  <h2>Team Statistics</h2>
  <?php renderTeamSummary($teams, $game, $homePlayers, $awayPlayers); ?>

  <div class="compare-toolbar">
    <h2>Player Statistics: <?= h($game['hsname'] ?? 'Home Team') ?> (Home Team)</h2>
    <div class="compare-controls">
      <span id="compareHint" class="compare-hint">Pilih 2 pemain (0/2)</span>
      <button type="button" id="toggleCompareBtn" class="btn-compare">Compare</button>
      <button type="button" id="letsCompareBtn" class="btn-lets-compare">Lets Compare</button>
    </div>
  </div>
  <?php renderPlayerTable($homePlayers, $game, 'home'); ?>

  <h2>Player Statistics: <?= h($game['asname'] ?? 'Away Team') ?> (Away Team)</h2>
  <?php renderPlayerTable($awayPlayers, $game, 'away'); ?>

  <div id="floatingCompareBar" class="floating-compare">
    <span id="floatingCompareNames">2 pemain terpilih</span>
    <button type="button" id="floatingLetsCompareBtn">Lets Compare</button>
  </div>

  <h2>Ringkasan untuk WhatsApp</h2>
  <section class="score-card">
    <p class="muted" style="margin-top:0">Format teks siap disalin ke grup WhatsApp.</p>
    <textarea id="waSummary" readonly rows="5" style="width:100%;padding:12px;border:1px solid #bbb;border-radius:7px;font:14px/1.6 Arial,sans-serif;resize:vertical"><?= h($waSummary) ?></textarea>
    <button type="button" id="copyWa" style="margin-top:10px;padding:10px 16px;border:0;border-radius:7px;background:#147d4a;color:#fff;font-weight:700;cursor:pointer">Salin untuk WhatsApp</button>
    <span id="copyStatus" class="muted" aria-live="polite" style="margin-left:10px"></span>
  </section>
  <script>
  document.getElementById('copyWa').addEventListener('click', async function () {
    const text = document.getElementById('waSummary').value;
    const status = document.getElementById('copyStatus');
    try {
      await navigator.clipboard.writeText(text);
      status.textContent = 'Berhasil disalin!';
    } catch (e) {
      const area = document.getElementById('waSummary');
      area.focus();
      area.select();
      status.textContent = 'Teks dipilih. Tekan Ctrl+C untuk menyalin.';
    }
  });
  </script>

  <h2>Top 3 Scorers</h2>
  <div class="cards">
    <?php foreach ($topScorers as $i => $pl): ?>
      <div class="card">
        <span class="badge">#<?= $i + 1 ?> · <?= h($pl['tsname'] ?? '') ?></span>
        <strong><?= h($pl['pname'] ?? '') ?></strong>
        <div class="points"><?= n($pl['point'] ?? 0) ?> <small>pts</small></div>
        <div class="muted"><?= h(positionName((string)($pl['position'] ?? ''))) ?> · Attack <?= n($pl['ats'] ?? 0) ?>/<?= n($pl['att'] ?? 0) ?> · Block <?= n($pl['bs'] ?? 0) ?> · Serve <?= n($pl['ss'] ?? 0) ?></div>
      </div>
    <?php endforeach; ?>
  </div>

  <h2>Top Performers by Category</h2>
  <div class="cards">
  <?php
  $categories = [
      'Attack points' => ['attackTop', 'value'],
      'Successful serves' => ['serveTop', 'value'],
      'Blocks' => ['blockTop', 'value'],
      'Digs' => ['defenseTop', 'value'],
  ];
  foreach ($ranking as $teamRank):
      foreach ($categories as $label => [$key, $valueKey]):
          $entries = $teamRank[$key] ?? [];
          if (!$entries) continue;
          $first = $entries[0];
  ?>
    <div class="card">
      <span class="badge"><?= h($label) ?> · <?= h($teamRank['tsname'] ?? '') ?></span>
      <strong><?= h($first['pname'] ?? '') ?></strong>
      <div class="points"><?= n($first[$valueKey] ?? 0) ?></div>
      <div class="muted">Success rate: <?= pct($first['successRate'] ?? 0) ?></div>
    </div>
  <?php endforeach; endforeach; ?>
  </div>

  <section class="player-modal" id="playerModal" aria-hidden="true">
    <div class="player-modal-box" role="dialog" aria-modal="true" aria-label="Player statistics">
      <div class="player-modal-top">
        <strong id="modalHeading">PLAYER PROFILE</strong>
        <div class="player-modal-actions">
          <button type="button" id="downloadPlayerCard">Download PNG</button>
          <button type="button" id="closePlayerCard">Tutup ✕</button>
        </div>
      </div>
      <canvas id="playerCanvas" width="720" height="960"></canvas>
    </div>
  </section>

  <script>
  (() => {
    const MATCH_META = <?= $matchMetaJson ?>;
    const modal = document.getElementById('playerModal');
    const canvas = document.getElementById('playerCanvas');
    const ctx = canvas.getContext('2d');
    const heading = document.getElementById('modalHeading');
    let currentName = 'kovo-stats';

    const txt = v => String(v ?? '').trim();
    const num = v => {
      if (typeof v === 'string') v = v.replace(/,/g, '').replace(/%/g, '').trim();
      const parsed = Number(v);
      return Number.isFinite(parsed) ? parsed : 0;
    };
    const fmt = (v, d=0) => num(v).toLocaleString('en-US', {
      minimumFractionDigits:d, maximumFractionDigits:d
    });

    function rr(x,y,w,h,r,fill,stroke=null) {
      ctx.beginPath(); ctx.roundRect(x,y,w,h,r);
      ctx.fillStyle=fill; ctx.fill();
      if (stroke) { ctx.strokeStyle=stroke; ctx.lineWidth=1.5; ctx.stroke(); }
    }
    function base(w,h) {
      canvas.width=w; canvas.height=h;
      const g=ctx.createLinearGradient(0,0,w,h);
      g.addColorStop(0,'#ffffff'); g.addColorStop(1,'#f5f6f7');
      ctx.fillStyle=g; ctx.fillRect(0,0,w,h);
      ctx.strokeStyle='#e3e6e8'; ctx.lineWidth=2; ctx.strokeRect(1,1,w-2,h-2);
    }
    function fitText(value,x,y,max,font,color='#20242a',align='center') {
      ctx.font=font;
      let t=txt(value);
      while(ctx.measureText(t).width>max && t.length>4) t=t.slice(0,-2)+'…';
      ctx.fillStyle=color;
      ctx.textAlign=align;
      ctx.fillText(t,x,y);
    }
    function drawStatBox(x,y,w,h,label,value) {
      rr(x,y,w,h,12,'#fff','#e0e3e6');
      const cx=x+w/2;
      fitText(label,cx,y+34,w-24,'bold 17px Arial','#78818a','center');
      fitText(value,cx,y+77,w-24,'bold 30px Arial','#20242a','center');
    }

    function drawPlayer(p,photo) {
      const W=720;
      const role=txt(p.position)||'-';
      const roleUpper=role.toUpperCase();
      const isSetter=roleUpper==='S';
      const isLiberoOrOH=roleUpper==='L' || roleUpper==='OH';
      const height=num(p.height);

      const coreStats=[
        ['ATTACK',fmt(p.ats)+' / '+fmt(p.att)],
        ['ATTACK %',fmt(p.atsp,2)+'%'],
        ['BACK ATTACK',fmt(p.bas)],
        ['BLOCK',fmt(p.bs)],
        ['SERVE ACE',fmt(p.ss)],
        ['DIG',fmt(p.ds)],
        ['RECEIVE',fmt(p.rs)],
        ['ERROR',fmt(p.err)]
      ];

      const rt = num(p.rt);
      const rs = num(p.rs);
      const rcvEff = rt > 0 ? (rs / rt) * 100 : 0;

      const extraStats = isSetter ? [
        ['SET TRY',fmt(p.sett)],
        ['SET SUCCESS',fmt(p.sets)],
        ['SET SUCCESS RATE',fmt(p.setsp,2)+'']
      ] : (isLiberoOrOH ? [
        ['RECEIVE TRY',fmt(rt)],
        ['RECEIVE SUCCESS',fmt(rs)],
        ['RECEIVE EFF %',fmt(rcvEff,2)+'%']
      ] : []);

      const cols=3,gap=12,startX=34,startY=466,cardH=104,rowGap=12;
      const cardW=(W-startX*2-gap*(cols-1))/cols;
      const coreRows=Math.ceil(coreStats.length/cols);
      const extraRows=extraStats.length > 0 ? 1 : 0;
      const totalRows=coreRows+extraRows;
      const H=Math.max(840,startY+totalRows*cardH+(totalRows-1)*rowGap+34);

      base(W,H);
      fitText(p.pname||'Unknown Player',W/2,58,650,'bold 38px Arial','#20242a','center');
      fitText(p.tsname||'',W/2,94,650,'24px Arial','#606870','center');

      const roleText=role, heightText=height ? height+' cm' : '';
      ctx.font='bold 22px Arial';
      const roleW=Math.max(68,ctx.measureText(roleText).width+38);
      const heightW=heightText ? Math.max(96,ctx.measureText(heightText).width+38) : 0;
      const badgeGap=12,totalBadgeW=roleW+heightW+(heightText?badgeGap:0);
      let bx=(W-totalBadgeW)/2;
      rr(bx,116,roleW,48,10,'#ffe58a');
      fitText(roleText,bx+roleW/2,147,roleW-16,'bold 22px Arial','#242424','center');
      if(heightText) {
        bx+=roleW+badgeGap;
        rr(bx,116,heightW,48,10,'#ffe58a');
        fitText(heightText,bx+heightW/2,147,heightW-16,'bold 22px Arial','#242424','center');
      }

      const photoX=34,photoY=190,photoW=280,photoH=250;
      rr(photoX-4,photoY-4,photoW+8,photoH+8,13,'#fff','#e1e4e7');
      ctx.save();
      ctx.beginPath();ctx.roundRect(photoX,photoY,photoW,photoH,9);ctx.clip();
      if(photo?.complete && photo.naturalWidth) {
        const scale=Math.max(photoW/photo.naturalWidth,photoH/photo.naturalHeight);
        const sw=photoW/scale,sh=photoH/scale;
        const sx=(photo.naturalWidth-sw)/2,sy=Math.max(0,(photo.naturalHeight-sh)*0.22);
        ctx.drawImage(photo,sx,sy,sw,sh,photoX,photoY,photoW,photoH);
      } else {
        ctx.fillStyle='#edf0f2';ctx.fillRect(photoX,photoY,photoW,photoH);
        fitText('PLAYER PHOTO',photoX+photoW/2,photoY+photoH/2+7,photoW-20,'bold 19px Arial','#92999f','center');
      }
      ctx.restore();

      const pointX=334,pointY=190,pointW=352,pointH=250;
      rr(pointX,pointY,pointW,pointH,13,'#fff','#e0e3e6');
      fitText('TOTAL POINTS',pointX+pointW/2,pointY+62,pointW-32,'bold 22px Arial','#737b83','center');
      fitText(fmt(p.point),pointX+pointW/2,pointY+162,pointW-32,'bold 86px Arial','#171a1e','center');

      coreStats.forEach((a,i)=>{
        const row=Math.floor(i/cols);
        const itemsInRow=(row===coreRows-1) ? (coreStats.length-row*cols) : cols;
        const posInRow=i%cols;
        const rowTotalW=itemsInRow*cardW+(itemsInRow-1)*gap;
        const rowStartX=(W-rowTotalW)/2;
        const cx=rowStartX+posInRow*(cardW+gap);
        const cy=startY+row*(cardH+rowGap);
        drawStatBox(cx,cy,cardW,cardH,a[0],a[1]);
      });

      if(extraStats.length > 0) {
        const extraY=startY+coreRows*(cardH+rowGap);
        extraStats.forEach((a,idx)=>{
          const cx=startX+idx*(cardW+gap);
          drawStatBox(cx,extraY,cardW,cardH,a[0],a[1]);
        });
      }

      ctx.textAlign='left';
    }

    function wrapCenteredLines(text, maxWidth, font, maxLines=2) {
      ctx.font = font;
      const words = txt(text).split(/\s+/).filter(Boolean);
      if (!words.length) return [''];
      const lines = [];
      let current = words[0];
      for (let i = 1; i < words.length; i++) {
        const next = current + ' ' + words[i];
        if (ctx.measureText(next).width <= maxWidth) {
          current = next;
        } else {
          lines.push(current);
          current = words[i];
          if (lines.length === maxLines - 1) {
            const rest = [current, ...words.slice(i + 1)].join(' ');
            let trimmed = rest;
            while (ctx.measureText(trimmed).width > maxWidth && trimmed.length > 4) {
              trimmed = trimmed.slice(0, -2) + '…';
            }
            lines.push(trimmed);
            return lines;
          }
        }
      }
      lines.push(current);
      return lines;
    }

    function drawHeadToHead(p1, p2, assets) {
      const W = 900, H = 900;
      canvas.width = W;
      canvas.height = H;

      // White background
      ctx.fillStyle = '#ffffff';
      ctx.fillRect(0, 0, W, H);

      // Top blue banner
      ctx.fillStyle = '#045b99';
      ctx.fillRect(0, 0, W, 74);
      fitText('Head-to-Head Comparison', W / 2, 48, W - 60, 'bold 31px Arial', '#ffffff', 'center');

      // Match title & date
      fitText(MATCH_META.title || 'MATCH COMPARISON', W / 2, 118, W - 60, 'bold 26px Arial', '#181c22', 'center');
      fitText(MATCH_META.date || '', W / 2, 152, W - 60, '22px Arial', '#5f6874', 'center');

      // Subtle divider under date
      ctx.strokeStyle = '#e5e7eb';
      ctx.lineWidth = 1.5;
      ctx.beginPath();
      ctx.moveTo(0, 174);
      ctx.lineTo(W, 174);
      ctx.stroke();

      // Faded team logo watermarks behind each player
      function drawWatermark(img, cx, cy) {
        if (!img?.complete || !img.naturalWidth) return;
        ctx.save();
        ctx.globalAlpha = 0.14;
        const maxW = 300, maxH = 300;
        const scale = Math.min(maxW / img.naturalWidth, maxH / img.naturalHeight);
        const w = img.naturalWidth * scale;
        const h = img.naturalHeight * scale;
        ctx.drawImage(img, cx - w / 2, cy - h / 2, w, h);
        ctx.restore();
      }
      drawWatermark(assets.logo1, 165, 420);
      drawWatermark(assets.logo2, 735, 420);

      // Player headers (Left & Right)
      function drawPlayerHeader(pl, cx) {
        const jersey = txt(pl.jersey);
        const baseName = txt(pl.pname) || 'Player';
        const fullName = jersey ? `${baseName} (#${jersey})` : baseName;
        const lines = wrapCenteredLines(fullName, 275, 'bold 23px Arial', 2);
        const startY = lines.length === 1 ? 225 : 212;
        lines.forEach((line, idx) => {
          fitText(line, cx, startY + idx * 28, 280, 'bold 23px Arial', '#181c22', 'center');
        });

        const parts = [];
        if (txt(pl.position)) parts.push(txt(pl.position));
        if (num(pl.height) > 0) parts.push(num(pl.height) + ' cm');
        if (txt(pl.age)) parts.push(txt(pl.age) + ' th');
        const subY = lines.length === 1 ? 263 : 268;
        fitText(parts.join(' | '), cx, subY, 280, '19px Arial', '#5f6874', 'center');
      }
      drawPlayerHeader(p1, 154);
      drawPlayerHeader(p2, 746);

      // Player photos at bottom left & bottom right
      function drawBottomPhoto(img, x, y, w, h) {
        if (img?.complete && img.naturalWidth) {
          const scale = Math.max(w / img.naturalWidth, h / img.naturalHeight);
          const sw = w / scale;
          const sh = h / scale;
          const sx = (img.naturalWidth - sw) / 2;
          const sy = Math.max(0, (img.naturalHeight - sh) * 0.14);
          ctx.drawImage(img, sx, sy, sw, sh, x, y, w, h);
        } else {
          ctx.save();
          ctx.fillStyle = 'rgba(238,242,246,0.85)';
          ctx.beginPath();
          ctx.roundRect(x + 24, y + 60, w - 48, h - 90, 16);
          ctx.fill();
          fitText('NO PHOTO', x + w / 2, y + h / 2 + 20, w - 60, 'bold 18px Arial', '#94a3b8', 'center');
          ctx.restore();
        }
      }
      drawBottomPhoto(assets.photo1, 0, 290, 298, 610);
      drawBottomPhoto(assets.photo2, 602, 290, 298, 610);

      // Center comparison table
      const rows = [
        { label: 'POINT',    v1: num(p1.point), v2: num(p2.point), text1: fmt(p1.point), text2: fmt(p2.point), lowerBetter: false },
        { label: 'ATTACK',   v1: num(p1.ats),   v2: num(p2.ats),   text1: fmt(p1.ats),   text2: fmt(p2.ats),   lowerBetter: false },
        { label: 'ATK RATE', v1: num(p1.atsp),  v2: num(p2.atsp),  text1: fmt(p1.atsp, 2) + '%', text2: fmt(p2.atsp, 2) + '%', lowerBetter: false },
        { label: 'RECEIVE',  v1: num(p1.rs),    v2: num(p2.rs),    text1: fmt(p1.rs),    text2: fmt(p2.rs),    lowerBetter: false },
        { label: 'ACE',      v1: num(p1.ss),    v2: num(p2.ss),    text1: fmt(p1.ss),    text2: fmt(p2.ss),    lowerBetter: false },
        { label: 'BLOCK',    v1: num(p1.bs),    v2: num(p2.bs),    text1: fmt(p1.bs),    text2: fmt(p2.bs),    lowerBetter: false },
        { label: 'DIG',      v1: num(p1.ds),    v2: num(p2.ds),    text1: fmt(p1.ds),    text2: fmt(p2.ds),    lowerBetter: false },
        { label: 'SET',      v1: num(p1.sets),  v2: num(p2.sets),  text1: fmt(p1.sets),  text2: fmt(p2.sets),  lowerBetter: false },
        { label: 'ERROR',    v1: num(p1.err),   v2: num(p2.err),   text1: fmt(p1.err),   text2: fmt(p2.err),   lowerBetter: true  }
      ];

      const tx = 301, ty = 278, tw = 298, rowH = 58;
      const col1W = 92, colMidW = 114, col2W = 92;
      const th = rows.length * rowH;

      // Table outer rounded clip
      ctx.save();
      ctx.beginPath();
      ctx.roundRect(tx, ty, tw, th, 10);
      ctx.clip();

      rows.forEach((r, i) => {
        const y = ty + i * rowH;
        const p1Win = r.lowerBetter ? (r.v1 < r.v2) : (r.v1 > r.v2);
        const p2Win = r.lowerBetter ? (r.v2 < r.v1) : (r.v2 > r.v1);

        // Left cell background
        ctx.fillStyle = p1Win ? '#c6dced' : '#ffffff';
        ctx.fillRect(tx, y, col1W, rowH);

        // Middle label cell background
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(tx + col1W, y, colMidW, rowH);

        // Right cell background
        ctx.fillStyle = p2Win ? '#c6dced' : '#ffffff';
        ctx.fillRect(tx + col1W + colMidW, y, col2W, rowH);

        // Grid borders
        ctx.strokeStyle = '#e5e7eb';
        ctx.lineWidth = 1;
        if (i > 0) {
          ctx.beginPath();
          ctx.moveTo(tx, y);
          ctx.lineTo(tx + tw, y);
          ctx.stroke();
        }
        ctx.beginPath();
        ctx.moveTo(tx + col1W, y);
        ctx.lineTo(tx + col1W, y + rowH);
        ctx.moveTo(tx + col1W + colMidW, y);
        ctx.lineTo(tx + col1W + colMidW, y + rowH);
        ctx.stroke();

        // Values & Label
        fitText(r.text1, tx + col1W / 2, y + 37, col1W - 10, 'bold 23px Arial', '#111827', 'center');
        fitText(r.label, tx + col1W + colMidW / 2, y + 35, colMidW - 10, 'bold 15px Arial', '#374151', 'center');
        fitText(r.text2, tx + col1W + colMidW + col2W / 2, y + 37, col2W - 10, 'bold 23px Arial', '#111827', 'center');
      });

      ctx.restore();

      // Table outer border
      ctx.strokeStyle = '#dfe3e8';
      ctx.lineWidth = 1.5;
      ctx.beginPath();
      ctx.roundRect(tx, ty, tw, th, 10);
      ctx.stroke();

      ctx.textAlign = 'left';
    }

    function loadLogo(url, callback) {
      url = String(url || '').trim();
      if (!url) { callback(null); return; }
      const img = new Image();
      img.onload = () => callback(img);
      img.onerror = () => callback(null);
      img.src = '?emblem=' + encodeURIComponent(url);
    }

    function loadPlayerPhoto(pcode, callback) {
      const code = txt(pcode);
      if (!/^\d{7}$/.test(code)) { callback(null); return; }
      const img = new Image();
      img.onload = () => callback(img);
      img.onerror = () => callback(null);
      img.src = '?photo=' + encodeURIComponent(code);
    }

    function drawTeamComparison(data,homeLogo,awayLogo) {
      const W=720,H=960;
      base(W,H);
      const home=data.home||{},away=data.away||{};
      const centerText=(value,x,y,font,color='#20242a')=>{
        ctx.font=font;ctx.fillStyle=color;ctx.textAlign='center';ctx.fillText(String(value),x,y);
      };
      function logo(img,x,y) {
        if(img?.complete && img.naturalWidth) {
          const maxW=150,maxH=105,scale=Math.min(maxW/img.naturalWidth,maxH/img.naturalHeight);
          const w=img.naturalWidth*scale,h=img.naturalHeight*scale;
          ctx.drawImage(img,x-w/2,y-h/2,w,h);
        }
      }
      logo(homeLogo,180,78);
      logo(awayLogo,540,78);
      centerText('VS',360,88,'bold 25px Arial','#38414a');

      const metrics=[
        ['TOTAL POINTS',home.point??0,away.point??0,'number'],
        ['ATTACK ATTEMPTS',home.att??0,away.att??0,'number'],
        ['ATTACK SUCCESS',home.ats??0,away.ats??0,'number'],
        ['ATTACK %',home.atsp??0,away.atsp??0,'percent'],
        ['BLOCK',home.bs??0,away.bs??0,'number'],
        ['SERVE ACE',home.ss??0,away.ss??0,'number'],
        ['DIG',home.ds??0,away.ds??0,'number'],
        ['RECEIVE',home.rs??0,away.rs??0,'number'],
        ['ERROR',home.err??0,away.err??0,'number']
      ];
      const x=24,y0=145,w=W-48,rowH=83;
      metrics.forEach((m,i)=>{
        const y=y0+i*rowH,left=num(m[1]),right=num(m[2]);
        rr(x,y,w,rowH,9,'#fff','#e2e5e8');
        const valueFormat=m[3]==='percent'?v=>fmt(v,2)+'%':v=>fmt(v);
        centerText(valueFormat(left),x+112,y+51,'bold 30px Arial');
        centerText(m[0],W/2,y+49,'bold 18px Arial','#59636d');
        centerText(valueFormat(right),x+w-112,y+51,'bold 30px Arial');
      });
      ctx.textAlign='left';
    }

    function showPlayer(p) {
      modal.classList.add('open'); modal.setAttribute('aria-hidden','false');
      currentName=(txt(p.pname)||'player').replace(/[^a-z0-9_-]+/gi,'_');
      heading.textContent='PLAYER PROFILE';
      drawPlayer(p,null);
      loadPlayerPhoto(p.pcode, img => {
        if (img) drawPlayer(p, img);
      });
    }

    function showHeadToHead(p1, p2) {
      modal.classList.add('open');
      modal.setAttribute('aria-hidden', 'false');
      const n1 = (txt(p1.pname) || 'p1').replace(/[^a-z0-9_-]+/gi, '_');
      const n2 = (txt(p2.pname) || 'p2').replace(/[^a-z0-9_-]+/gi, '_');
      currentName = `${n1}-vs-${n2}`;
      heading.textContent = 'HEAD-TO-HEAD COMPARISON';

      const assets = { photo1: null, photo2: null, logo1: null, logo2: null };
      const redraw = () => drawHeadToHead(p1, p2, assets);
      redraw();

      loadPlayerPhoto(p1.pcode, img => { assets.photo1 = img; redraw(); });
      loadPlayerPhoto(p2.pcode, img => { assets.photo2 = img; redraw(); });
      loadLogo(p1.emblem || MATCH_META.homeLogo, img => { assets.logo1 = img; redraw(); });
      loadLogo(p2.emblem || MATCH_META.awayLogo, img => { assets.logo2 = img; redraw(); });
    }

    function showTeam(data) {
      modal.classList.add('open'); modal.setAttribute('aria-hidden','false');
      currentName='team-comparison';
      heading.textContent='TEAM COMPARISON';
      drawTeamComparison(data,null,null);
      let homeDone=false,awayDone=false,homeImg=null,awayImg=null;
      const finish=()=>{
        if(homeDone && awayDone) drawTeamComparison(data,homeImg,awayImg);
      };
      loadLogo(data.home?.logo,img=>{homeImg=img;homeDone=true;finish();});
      loadLogo(data.away?.logo,img=>{awayImg=img;awayDone=true;finish();});
    }

    // Compare Mode State & Handlers
    let compareMode = false;
    let selectedOrder = []; // preserves selection order [uid1, uid2]
    const toggleCompareBtn = document.getElementById('toggleCompareBtn');
    const letsCompareBtn = document.getElementById('letsCompareBtn');
    const floatingCompareBar = document.getElementById('floatingCompareBar');
    const floatingCompareNames = document.getElementById('floatingCompareNames');
    const floatingLetsCompareBtn = document.getElementById('floatingLetsCompareBtn');
    const compareHint = document.getElementById('compareHint');
    const allChecks = Array.from(document.querySelectorAll('.compare-check'));

    function updateCompareUI() {
      const count = selectedOrder.length;
      compareHint.textContent = `Pilih 2 pemain (${count}/2)`;

      // Disable unchecked boxes when 2 players are selected; re-enable when < 2
      allChecks.forEach(cb => {
        if (!cb.checked) {
          cb.disabled = count >= 2;
        } else {
          cb.disabled = false;
        }
      });

      const ready = compareMode && count === 2;
      letsCompareBtn.classList.toggle('visible', ready);
      floatingCompareBar.classList.toggle('visible', ready);

      if (ready) {
        const p1 = getSelectedPlayer(selectedOrder[0]);
        const p2 = getSelectedPlayer(selectedOrder[1]);
        floatingCompareNames.textContent = `${txt(p1?.pname)} vs ${txt(p2?.pname)}`;
      }
    }

    function getSelectedPlayer(uid) {
      const cb = allChecks.find(item => item.dataset.uid === uid);
      if (!cb) return null;
      try {
        return JSON.parse(cb.dataset.player);
      } catch (e) {
        return null;
      }
    }

    toggleCompareBtn.addEventListener('click', () => {
      compareMode = !compareMode;
      document.body.classList.toggle('compare-mode', compareMode);
      toggleCompareBtn.classList.toggle('active', compareMode);
      toggleCompareBtn.textContent = compareMode ? 'Batal Compare' : 'Compare';
      compareHint.classList.toggle('visible', compareMode);

      if (!compareMode) {
        selectedOrder = [];
        allChecks.forEach(cb => {
          cb.checked = false;
          cb.disabled = false;
        });
      }
      updateCompareUI();
    });

    allChecks.forEach(cb => {
      cb.addEventListener('change', () => {
        const uid = cb.dataset.uid;
        if (cb.checked) {
          if (selectedOrder.length >= 2) {
            cb.checked = false;
            return;
          }
          if (!selectedOrder.includes(uid)) {
            selectedOrder.push(uid);
          }
        } else {
          selectedOrder = selectedOrder.filter(id => id !== uid);
        }
        updateCompareUI();
      });
    });

    function triggerComparePopup() {
      if (selectedOrder.length !== 2) return;
      const p1 = getSelectedPlayer(selectedOrder[0]);
      const p2 = getSelectedPlayer(selectedOrder[1]);
      if (p1 && p2) {
        showHeadToHead(p1, p2);
      }
    }

    letsCompareBtn.addEventListener('click', triggerComparePopup);
    floatingLetsCompareBtn.addEventListener('click', triggerComparePopup);

    document.addEventListener('click',e=>{
      const player=e.target.closest('.player-link');
      const team=e.target.closest('.team-link');
      if(player) {
        // If in compare mode, clicking the player name also toggles their checkbox conveniently
        if (compareMode) {
          const rowCheck = player.closest('.player-cell')?.querySelector('.compare-check');
          if (rowCheck && !rowCheck.disabled) {
            rowCheck.checked = !rowCheck.checked;
            rowCheck.dispatchEvent(new Event('change'));
          }
          return;
        }
        try { showPlayer(JSON.parse(player.dataset.player)); }
        catch(err) { console.error('Invalid player data',err); }
      }
      if(team) {
        try { showTeam(JSON.parse(team.dataset.team)); }
        catch(err) { console.error('Invalid team comparison data',err); }
      }
    });

    function close() {
      modal.classList.remove('open'); modal.setAttribute('aria-hidden','true');
    }
    document.getElementById('closePlayerCard').addEventListener('click',close);
    modal.addEventListener('click',e=>{if(e.target===modal)close();});
    document.addEventListener('keydown',e=>{if(e.key==='Escape')close();});
    document.getElementById('downloadPlayerCard').addEventListener('click',()=>{
      const a=document.createElement('a');
      a.download=currentName+'-kovo-stats.png';
      a.href=canvas.toDataURL('image/png');
      a.click();
    });
  })();
  </script>

  <footer>Data source: KOVO official statistics API. Tables can be scrolled horizontally on smaller screens.</footer>
</main>
</body>
</html>