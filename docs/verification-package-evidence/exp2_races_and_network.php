<?php

declare(strict_types=1);
// M1 extended experiments: races with other operations + network cut at COMMIT (via proxy on 33908).

function conn(int $lockWait = 1, int $port = 33907): PDO
{
    $p = new PDO("mysql:host=127.0.0.1;port=$port;dbname=m1;charset=utf8mb4", 'root', 'm1test', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $p->exec("SET SESSION innodb_lock_wait_timeout = {$lockWait}");
    return $p;
}
$admin = conn();
$admin->exec('DROP TABLE IF EXISTS flows2');
$admin->exec("CREATE TABLE flows2 (
  flow_id VARCHAR(32) PRIMARY KEY, scope_id VARCHAR(32) NOT NULL, state VARCHAR(24) NOT NULL,
  consume_token VARCHAR(32) NULL, consume_until DATETIME NULL, active_slot TINYINT NULL,
  ended_at DATETIME NULL,
  UNIQUE KEY uq_slot (scope_id, active_slot), KEY k_state (state, ended_at),
  CHECK (active_slot IS NULL OR active_slot = 1)
) ENGINE=InnoDB");

$results = [];
function rec(string $id, string $what, bool $ok, string $d = ''): void
{
    global $results;
    $results[] = [$id, $what, $ok ? 'PASS' : 'FAIL', $d];
    printf("[%s] %-4s %s%s\n", $ok ? 'PASS' : 'FAIL', $id, $what, $d ? " -- $d" : '');
}
function seed(PDO $a, string $until = '2099-01-01 00:00:00'): void
{
    $a->exec('DELETE FROM flows2');
    $a->prepare("INSERT INTO flows2 VALUES ('F1','S1','consuming','T1',?,1,NULL)")->execute([$until]);
}
function st(PDO $a, string $id = 'F1'): string
{
    $r = $a->query("SELECT state FROM flows2 WHERE flow_id='$id'")->fetchColumn();
    return $r === false ? '<deleted>' : (string) $r;
}
function tx(PDO $c, string $sql): array
{
    $t = microtime(true);
    try {
        return ['ok', $c->exec($sql), round(microtime(true) - $t, 2)];
    } catch (PDOException $e) {
        return ['err', (string) $e->errorInfo[1], round(microtime(true) - $t, 2)];
    }
}
const FIN = "UPDATE flows2 SET state='consumed', active_slot=NULL, ended_at=NOW() WHERE flow_id='F1' AND state='consuming' AND consume_token='T1' AND consume_until > NOW()";
const REL = "UPDATE flows2 SET state='active', consume_token=NULL, consume_until=NULL WHERE flow_id='F1' AND state='consuming' AND consume_token='T1' AND consume_until > NOW()";
const INV = "UPDATE flows2 SET state='invalidated', active_slot=NULL, ended_at=NOW() WHERE scope_id='S1' AND state IN ('open','active','consuming')";
const SUP = "UPDATE flows2 SET state='superseded', active_slot=NULL, ended_at=NOW() WHERE scope_id='S1' AND state IN ('open','active')";
const NEWFLOW = "INSERT INTO flows2 (flow_id,scope_id,state,active_slot) VALUES ('F2','S1','open',1)";

// ---- R1 startFlow vs consuming (maxLiveFlows=1 via unique active_slot)
seed($admin);
$L = conn(1);
$n = $L->exec(SUP); // supersede must not touch consuming
rec('r1a', 'supersede statement does not cancel a consuming flow', $n === 0 && st($admin) === 'consuming', "rows=$n state=" . st($admin));
[$k, $v] = tx($L, NEWFLOW);
rec('r1b', 'new live flow insert blocked by unique active_slot while consuming (1062)', $k === 'err' && $v === '1062', "insert=$k/$v");
$C = conn();
$C->beginTransaction();
$C->exec(FIN);
$C->rollBack();
[$k, $v] = tx($L, REL);
[$k2, $v2] = tx($L, NEWFLOW);
rec('r1c', 'after consumer rollback + release, slot still held (new insert blocked)', $v === 1 && $k2 === 'err' && $v2 === '1062', "release=$v insert=$k2/$v2");
seed($admin);
$C = conn();
$C->beginTransaction();
$C->exec(FIN);
[$k, $v, $dt] = tx(conn(1), NEWFLOW);
$C->commit();
[$k2, $v2] = tx(conn(1), NEWFLOW);
rec('r1d', 'insert during uncommitted finalize waits (1205); after commit slot is free and insert succeeds', $k === 'err' && $v === '1205' && $k2 === 'ok', "during=$k/$v after=$k2/$v2");

// ---- R2 purge vs consuming
seed($admin);
$admin->exec("INSERT INTO flows2 VALUES ('OLD','S9','consumed',NULL,NULL,NULL,'2000-01-01 00:00:00')");
$C = conn();
$C->beginTransaction();
$C->exec(FIN);
[$k, $v, $dt] = tx(conn(1), "DELETE FROM flows2 WHERE state IN ('consumed','expired','exhausted','superseded','invalidated','released','consume_unconfirmed') AND ended_at < NOW() - INTERVAL 1 DAY");
rec('r2a', 'naive purge DELETE (state filter) blocked by consumer-held row? ', true, "purge=$k/$v after {$dt}s (informational)");
$C->rollBack();
seed($admin);
$admin->exec("INSERT INTO flows2 VALUES ('OLD','S9','consumed',NULL,NULL,NULL,'2000-01-01 00:00:00')");
$C = conn();
$C->beginTransaction();
$C->exec(FIN);
$P = conn(1);
$P->beginTransaction();
$ids = $P->query("SELECT flow_id FROM flows2 WHERE state IN ('consumed','consume_unconfirmed','expired','exhausted','superseded','invalidated','released') AND ended_at < NOW() - INTERVAL 1 DAY ORDER BY ended_at LIMIT 100 FOR UPDATE SKIP LOCKED")->fetchAll(PDO::FETCH_COLUMN);
foreach ($ids as $i) {
    $P->exec("DELETE FROM flows2 WHERE flow_id='$i'");
}
$P->commit();
$C->rollBack();
rec('r2b', 'purge via SELECT..FOR UPDATE SKIP LOCKED + delete by PK: no block, deletes only old terminal, consuming untouched', $ids === ['OLD'] && st($admin) === 'consuming', 'purged=' . json_encode($ids) . ' F1=' . st($admin));

// ---- R3 erase vs finalize
seed($admin);
$C = conn();
$C->beginTransaction();
$C->exec(FIN);
[$k, $v] = tx(conn(1), "DELETE FROM flows2 WHERE scope_id='S1'");
$C->commit();
rec('r3a', 'erase while consumer holds finalized row: waits/1205; consumed row survives until retried', $k === 'err' && $v === '1205' && st($admin) === 'consumed', "erase=$k/$v state=" . st($admin));
[$k, $v] = tx(conn(1), "DELETE FROM flows2 WHERE scope_id='S1'");
rec('r3b', 'erase retried after commit removes the row', $k === 'ok' && st($admin) === '<deleted>', "erase=$k/$v");
seed($admin);
tx(conn(1), "DELETE FROM flows2 WHERE scope_id='S1'");
$C = conn();
$C->beginTransaction();
$fin = $C->exec(FIN);
$C->rollBack();
rec('r3c', 'erase then finalize: finalize 0 rows (fail closed)', $fin === 0, "finalize=$fin");

// ---- R4 second verify (flow-state read) during consuming
seed($admin);
$C = conn();
$C->beginTransaction();
$C->exec(FIN);
$V = conn(1);
$V->beginTransaction();
try {
    $V->query("SELECT state FROM flows2 WHERE flow_id='F1' FOR UPDATE")->fetchAll();
    $a = 'acquired';
} catch (PDOException $e) {
    $a = 'err' . $e->errorInfo[1];
}
$V->rollBack();
$V->beginTransaction();
try {
    $x = $V->query("SELECT state FROM flows2 WHERE flow_id='F1' FOR UPDATE SKIP LOCKED")->fetchAll(PDO::FETCH_COLUMN);
    $b = 'rows=' . count($x);
} catch (PDOException $e) {
    $b = 'err' . $e->errorInfo[1];
}
$V->rollBack();
$V->beginTransaction();
$plain = $V->query("SELECT state FROM flows2 WHERE flow_id='F1'")->fetchColumn();
$V->rollBack();
$C->rollBack();
rec('r4', 'verify-style read of a flow row locked by consumer', $a === 'err1205' && $b === 'rows=0' && $plain === 'consuming', "FOR UPDATE=$a SKIP LOCKED=$b plain-read=$plain");

// ---- R5 release x invalidate x sweep, all permutations + concurrent
foreach (['rel_inv' => [REL, INV], 'inv_rel' => [INV, REL]] as $name => [$o1, $o2]) {
    seed($admin);
    $x = conn(1);
    $y = conn(1);
    $x->exec($o1);
    $y->exec($o2);
    rec("r5-$name", "release/invalidate order $name: final state invalidated, never active", st($admin) === 'invalidated', 'state=' . st($admin));
}
seed($admin);
$pid = pcntl_fork();
if ($pid === 0) {
    $c = conn(3);
    usleep(random_int(0, 3000));
    $c->exec(REL);
    posix_kill(getmypid(), SIGKILL);
}
$d = conn(3);
usleep(random_int(0, 3000));
$d->exec(INV);
pcntl_waitpid($pid, $s);
rec('r5-conc', 'concurrent release vs invalidate: final invalidated', st($admin) === 'invalidated', 'state=' . st($admin));
// Opposite danger: invalidate first, THEN release must not resurrect
seed($admin);
conn(1)->exec(INV);
$n = conn(1)->exec(REL);
rec('r5-noresurrect', 'release after invalidate affects 0 rows', $n === 0 && st($admin) === 'invalidated', "rows=$n");

// ---- R6/R7 clock boundary + sweep vs in-flight finalize
seed($admin, date('Y-m-d H:i:s', time() + 3));
$C = conn();
$C->beginTransaction();
$fin = $C->exec(FIN);              // finalize BEFORE until: 1 row
sleep(4);                          // until passes while tx still open
$SW = "UPDATE flows2 SET state='consume_unconfirmed', active_slot=NULL, ended_at=NOW() WHERE state='consuming' AND consume_until <= NOW()";
[$k, $v] = tx(conn(1), $SW);
$C->commit();
[$k2, $v2] = tx(conn(1), $SW);
rec('r6', 'finalize before until, commit after until: sweep waits (1205) during tx, then sees consumed and changes nothing', $fin === 1 && $k === 'err' && $v === '1205' && $k2 === 'ok' && $v2 === 0 && st($admin) === 'consumed', "fin=$fin sweepDuring=$k/$v sweepAfter=$k2/$v2 state=" . st($admin));
seed($admin, date('Y-m-d H:i:s', time() + 2));
$C = conn();
$C->beginTransaction();
sleep(3);
$fin = $C->exec(FIN);
$C->rollBack();
rec('r7', 'finalize attempted after until (tx opened before): 0 rows', $fin === 0, "fin=$fin");

// ---- N network cut at COMMIT via proxy
function viaProxy(): PDO
{
    return conn(5, 33908);
}
function setMode(string $m): void
{
    file_put_contents(__DIR__ . '/proxy.mode', $m);
    usleep(200000);
}

foreach (['drop_before' => 'consuming', 'drop_after' => 'consumed'] as $mode => $expect) {
    seed($admin);
    $P = viaProxy();
    $P->beginTransaction();
    $P->exec(FIN);
    setMode($mode);
    $err = '';
    try {
        $P->commit();
        $err = 'commit-returned-ok';
    } catch (Throwable $e) {
        $err = get_class($e) . ':' . ($e instanceof PDOException ? ($e->errorInfo[1] ?? '?') : '?');
    }
    setMode('pass');
    usleep(800000);
    $s = st($admin);
    rec("n-$mode", "COMMIT $mode: client sees error ($err); server truth=$s", $err !== 'commit-returned-ok' && $s === $expect, "client=$err truth=$s");
    // policy checks after ambiguity
    [$k, $v] = tx(conn(1), REL);
    if ($mode === 'drop_after') {
        rec("n-$mode-rel", 'release after ambiguous-but-committed: refused (0 rows)', $v === 0 && st($admin) === 'consumed', "release=$k/$v");
    } else {
        rec("n-$mode-rel", 'release after ambiguous-but-rolled-back: DB proves non-commit (lock free + state consuming) => restores; consumer must treat as allowed only if effect shared the same DB tx', $v === 1 && st($admin) === 'active', "release=$k/$v state=" . st($admin));
    }
}

// delayed COMMIT: release during the in-flight window must not succeed
seed($admin);
$P = viaProxy();
$P->beginTransaction();
$P->exec(FIN);
setMode('delay');
$pid = pcntl_fork();
if ($pid === 0) {
    try {
        $P->commit();
    } catch (Throwable $e) {
    } posix_kill(getmypid(), SIGKILL);
}
usleep(1200000);   // COMMIT is held by proxy (3s), tx still open on server
[$k, $v, $dt] = tx(conn(1), REL);
$during = st($admin);
pcntl_waitpid($pid, $s);
setMode('pass');
usleep(300000);
[$k2, $v2] = tx(conn(1), REL);
rec('n-delay', 'release while COMMIT is in flight: blocked (1205), then refused after it commits', $k === 'err' && $v === '1205' && $during === 'consuming' && $v2 === 0 && st($admin) === 'consumed', "during=$k/$v/$during after=$k2/$v2 final=" . st($admin));

// unknown outcome, consumer does nothing: sweep must go terminal not active
seed($admin, date('Y-m-d H:i:s', time() + 2));
$P = viaProxy();
$P->beginTransaction();
$P->exec(FIN);
setMode('drop_before');
try {
    $P->commit();
} catch (Throwable $e) {
} setMode('pass');
sleep(3);
conn(1)->exec("UPDATE flows2 SET state='consume_unconfirmed', active_slot=NULL, ended_at=NOW() WHERE state='consuming' AND consume_until <= NOW()");
rec('n-unconfirmed', 'ambiguous outcome with no consumer confirmation: reservation ends terminal after expiry, never restored', st($admin) === 'consume_unconfirmed', 'state=' . st($admin));

$fail = array_filter($results, static fn($r) => $r[2] === 'FAIL');
printf("\nTOTAL %d, FAIL %d\n", count($results), count($fail));
file_put_contents(__DIR__ . '/results/exp2.json', json_encode($results, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
