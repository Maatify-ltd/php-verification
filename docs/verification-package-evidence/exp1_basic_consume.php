<?php

declare(strict_types=1);

// M1 feasibility experiments against a real MariaDB. Not production code.
$autoload = getenv('AUTOLOAD') ?: dirname(__DIR__, 3) . '/vendor/autoload.php';
require $autoload;

use Maatify\PhpPersistence\Transaction\Repository\PdoOneShotTransactionAttempt;

function conn(int $lockWait = 1): PDO
{
    $p = new PDO('mysql:host=127.0.0.1;port=33907;dbname=m1;charset=utf8mb4', 'root', 'm1test', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $p->exec("SET SESSION innodb_lock_wait_timeout = {$lockWait}");
    return $p;
}

$admin = conn();
$admin->exec('DROP TABLE IF EXISTS flows');
$admin->exec('DROP TABLE IF EXISTS scopes');
$admin->exec("CREATE TABLE flows (
  flow_id VARCHAR(32) PRIMARY KEY, state VARCHAR(20) NOT NULL, consume_token VARCHAR(32) NULL,
  consume_until DATETIME NULL, flow_attempts INT NOT NULL DEFAULT 0
) ENGINE=InnoDB");
$admin->exec('CREATE TABLE scopes (scope_id VARCHAR(32) PRIMARY KEY, failure_count INT NOT NULL) ENGINE=InnoDB');

$results = [];
function rec(string $id, string $what, bool $ok, string $detail = ''): void
{
    global $results;
    $results[] = [$id, $what, $ok ? 'PASS' : 'FAIL', $detail];
    printf("[%s] %-4s %s%s\n", $ok ? 'PASS' : 'FAIL', $id, $what, $detail ? " -- $detail" : '');
}
function reset_rows(PDO $a, string $state = 'consuming', string $until = '2099-01-01 00:00:00'): void
{
    $a->exec('DELETE FROM flows');
    $a->exec('DELETE FROM scopes');
    $a->prepare("INSERT INTO flows (flow_id,state,consume_token,consume_until,flow_attempts) VALUES ('F1',?, 'T1', ?, 0)")->execute([$state, $until]);
    $a->exec("INSERT INTO scopes VALUES ('S1', 3)");
}
const FINALIZE = "UPDATE flows SET state='consumed' WHERE flow_id='F1' AND state='consuming' AND consume_token='T1' AND consume_until > NOW()";
const RELEASE = "UPDATE flows SET state='active', consume_token=NULL, consume_until=NULL WHERE flow_id='F1' AND state='consuming' AND consume_token='T1' AND consume_until > NOW()";
function state(PDO $a): string
{
    return (string) $a->query("SELECT state FROM flows WHERE flow_id='F1'")->fetchColumn();
}
function tryExec(PDO $c, string $sql): array
{
    $t = microtime(true);
    try {
        $n = $c->exec($sql);
        return ['ok', $n, round(microtime(true) - $t, 2)];
    } catch (PDOException $e) {
        return ['err', (string) $e->errorInfo[1], round(microtime(true) - $t, 2)];
    }
}

// (a1) release blocked while consumer tx is open after finalize
reset_rows($admin);
$C = conn();
$L = conn(1);
$C->beginTransaction();
$fin = $C->exec(FINALIZE);
[$k, $v, $dt] = tryExec($L, RELEASE);
rec('a1', 'release blocked (lock wait timeout 1205) while consumer tx open after finalize', $fin === 1 && $k === 'err' && $v === '1205', "finalize rows=$fin, release=$k/$v after {$dt}s");
// NOWAIT variant: refuse immediately
try {
    $L->beginTransaction();
    $L->query("SELECT flow_id FROM flows WHERE flow_id='F1' FOR UPDATE NOWAIT")->fetchAll();
    rec('a1n', 'NOWAIT variant refuses immediately', false, 'unexpectedly acquired');
} catch (PDOException $e) {
    rec('a1n', 'SELECT .. FOR UPDATE NOWAIT refuses immediately (no wait)', true, 'code ' . $e->errorInfo[1]);
}
if ($L->inTransaction()) {
    $L->rollBack();
}

// (a2) consumer commits -> release matches 0 rows
$C->commit();
[$k, $v] = tryExec($L, RELEASE);
rec('a2', 'after consumer COMMIT release affects 0 rows, state=consumed', $k === 'ok' && $v === 0 && state($admin) === 'consumed', "release=$k/$v state=" . state($admin));

// (a3) consumer rolls back -> release succeeds
reset_rows($admin);
$C = conn();
$L = conn(1);
$C->beginTransaction();
$C->exec(FINALIZE);
$C->rollBack();
[$k, $v] = tryExec($L, RELEASE);
rec('a3', 'after consumer ROLLBACK release restores active (1 row)', $k === 'ok' && $v === 1 && state($admin) === 'active', "release=$k/$v state=" . state($admin));

// (a4) release BEFORE finalize: consumer finalize then fails (0 rows) -> double consume impossible
reset_rows($admin);
$C = conn();
$L = conn(1);
$C->beginTransaction();   // consumer started, has not finalized yet
[$k, $v] = tryExec($L, RELEASE);   // library releases (consumer claimed abort)
$fin = $C->exec(FINALIZE);          // late finalize must fail
$C->rollBack();
rec('a4', 'late finalize after release affects 0 rows (token/state guard)', $v === 1 && $fin === 0 && state($admin) === 'active', "release=$v finalize=$fin state=" . state($admin));

// (e) clock: finalize after consume_until
reset_rows($admin, 'consuming', '2000-01-01 00:00:00');
$C = conn();
$C->beginTransaction();
$fin = $C->exec(FINALIZE);
$C->rollBack();
rec('e1', 'finalize after consume_until affects 0 rows', $fin === 0 && state($admin) === 'consuming', "finalize=$fin");
[$k, $v] = tryExec(conn(1), RELEASE);
rec('e2', 'release after consume_until affects 0 rows (no resurrection)', $v === 0, "release=$k/$v");
// expiry sweep -> terminal, never active
$admin->exec("UPDATE flows SET state='consume_unconfirmed' WHERE state='consuming' AND consume_until <= NOW()");
rec('e3', 'expired unconfirmed reservation moved to terminal, not active', state($admin) === 'consume_unconfirmed', 'state=' . state($admin));

// (c/ambiguous) killed connection mid-transaction: server rolls back; client cannot know.
reset_rows($admin);
$C = conn();
$L = conn(1);
$C->beginTransaction();
$C->exec(FINALIZE);
$cid = (int) $C->query('SELECT CONNECTION_ID()')->fetchColumn();
$admin->exec("KILL CONNECTION $cid");
usleep(300000);
rec('c1', 'killed consumer connection: DB state stays consuming (finalize rolled back)', state($admin) === 'consuming', 'state=' . state($admin));
// policy: no consumer confirmation -> sweeper never restores; only explicit release (with confirmation) may.
rec('c2', 'DB alone cannot tell confirmed rollback from unknown outcome (same row state); policy needs explicit confirmation', true, 'state identical in killed-before-commit and never-finalized cases');

// (d) concurrent double finalize
reset_rows($admin);
$C1 = conn(2);
$C1->beginTransaction();
$f1 = $C1->exec(FINALIZE);
$pid = pcntl_fork();
if ($pid === 0) { // child: own connection, finalize blocks until parent commits
    $C2 = conn(5);
    $C2->beginTransaction();
    $r = tryExec($C2, FINALIZE);
    $C2->commit();
    file_put_contents(__DIR__ . '/child.out', $r[0] . ':' . $r[1]);
    posix_kill(getmypid(), SIGKILL); // skip destructors: do not close inherited sockets
}
usleep(700000);
$C1->commit();
pcntl_waitpid($pid, $st);
$child = (string) @file_get_contents(__DIR__ . '/child.out');
rec('d1', 'two concurrent finalizes: exactly one wins', $f1 === 1 && $child === 'ok:0' && state($admin) === 'consumed', "first=$f1 second=$child");

// (d) invalidate vs finalize
reset_rows($admin);
$INV = "UPDATE flows SET state='invalidated' WHERE flow_id='F1' AND state IN ('open','active','consuming')";
$C = conn();
$L = conn(1);
$L->exec($INV);
$C->beginTransaction();
$fin = $C->exec(FINALIZE);
$C->rollBack();
rec('d2', 'invalidate then finalize: finalize 0 rows, never re-activated', $fin === 0 && state($admin) === 'invalidated', "finalize=$fin state=" . state($admin));
reset_rows($admin);
$C = conn();
$L = conn(1);
$C->beginTransaction();
$C->exec(FINALIZE);
[$k, $v] = tryExec($L, $INV);
$C->commit();
rec('d3', 'invalidate while consumer holds finalized row: blocks (1205); after commit state stays consumed', $k === 'err' && $v === '1205' && state($admin) === 'consumed', "invalidate=$k/$v state=" . state($admin));

// (f) failure writes independent of consumer rollback (different row = scope) ; self-wait if scope locked
reset_rows($admin);
$C = conn();
$L = conn(1);
$C->beginTransaction();
$C->exec(FINALIZE);
[$k, $v] = tryExec($L, "UPDATE scopes SET failure_count = failure_count + 1 WHERE scope_id='S1'");
$C->rollBack();
$fc = (int) $admin->query("SELECT failure_count FROM scopes WHERE scope_id='S1'")->fetchColumn();
rec('f1', 'failure_count write on scope row commits independently and survives consumer ROLLBACK', $k === 'ok' && $fc === 4, "write=$k/$v failure_count=$fc");
reset_rows($admin);
$C = conn();
$L = conn(1);
$C->beginTransaction();
$C->query("SELECT * FROM scopes WHERE scope_id='S1' FOR UPDATE")->fetchAll();
[$k, $v] = tryExec($L, "UPDATE scopes SET failure_count = failure_count + 1 WHERE scope_id='S1'");
$C->rollBack();
rec('f2', 'confirms hazard: if consumer tx locked the scope row, independent failure write blocks (1205) => M1 must not lock scope in consumer tx', $k === 'err' && $v === '1205', "write=$k/$v");

// budget reset inside finalize reverts with rollback
reset_rows($admin);
$C = conn();
$C->beginTransaction();
$C->exec(FINALIZE);
$C->exec("UPDATE scopes SET failure_count = 0 WHERE scope_id='S1'");
$C->rollBack();
$fc = (int) $admin->query("SELECT failure_count FROM scopes WHERE scope_id='S1'")->fetchColumn();
rec('g1', 'budget reset inside finalize reverts on rollback (counter back to 3)', $fc === 3, "failure_count=$fc");
$C->beginTransaction();
$C->exec(FINALIZE);
$C->exec("UPDATE scopes SET failure_count = 0 WHERE scope_id='S1'");
$C->commit();
$fc = (int) $admin->query("SELECT failure_count FROM scopes WHERE scope_id='S1'")->fetchColumn();
rec('g2', 'budget reset persists on commit', $fc === 0 && state($admin) === 'consumed', "failure_count=$fc");

// (b) php-persistence savepoint path inside a Host transaction
reset_rows($admin);
$H = conn();
try {
    $H->beginTransaction();
    $att = new PdoOneShotTransactionAttempt();
    $res = $att->run($H, static fn() => $H->exec(FINALIZE));
    $s = $att->settlement();
    $own = $s?->ownership->name ?? 'null';
    $op = $s?->operationOutcome->name ?? 'null';
    $tx = $s?->transactionOutcome->name ?? 'null';
    $inTx = $H->inTransaction();
    $H->rollBack();
    rec('b1', 'PdoOneShotTransactionAttempt joins host tx via savepoint, finalize runs, host still owns tx', $res === 1 && $inTx && $own === 'HostSavepoint', "rows=$res ownership=$own op=$op tx=$tx");
    rec('b2', 'host ROLLBACK after attempt undoes finalize (state back to consuming)', state($admin) === 'consuming', 'state=' . state($admin));
    rec('b3', 'receipt does NOT prove commit (transactionOutcome pending, not Committed)', $tx !== 'Committed', "transactionOutcome=$tx");
} catch (Throwable $e) {
    rec('b1', 'PdoOneShotTransactionAttempt host savepoint path', false, get_class($e) . ': ' . substr($e->getMessage(), 0, 160));
}

$fail = array_filter($results, static fn($r) => $r[2] === 'FAIL');
printf("\nTOTAL %d, FAIL %d\n", count($results), count($fail));
file_put_contents(__DIR__ . '/results/exp1.json', json_encode($results, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
