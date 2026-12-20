<?php

declare(strict_types=1);
function conn(int $w = 1): PDO
{
    $p = new PDO('mysql:host=127.0.0.1;port=33907;dbname=m1;charset=utf8mb4', 'root', 'm1test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $p->exec("SET SESSION innodb_lock_wait_timeout=$w");
    return $p;
}
$a = conn();
$a->exec('DROP TABLE IF EXISTS fl3');
$a->exec('DROP TABLE IF EXISTS sc3');
$a->exec("CREATE TABLE fl3 (flow_id VARCHAR(32) PRIMARY KEY, scope_id VARCHAR(32), state VARCHAR(24), consume_until DATETIME, ended_at DATETIME(3) NULL) ENGINE=InnoDB");
$a->exec("CREATE TABLE sc3 (scope_id VARCHAR(32) PRIMARY KEY, failure_count INT, reset_applied_at DATETIME(3) NOT NULL) ENGINE=InnoDB");
function seed(PDO $a)
{
    $a->exec('DELETE FROM fl3');
    $a->exec('DELETE FROM sc3');
    $a->exec("INSERT INTO fl3 VALUES ('F1','S1','consuming','2099-01-01',NULL)");
    $a->exec("INSERT INTO sc3 VALUES ('S1',3,'2000-01-01')");
}
function tx(PDO $c, string $s): array
{
    try {
        return ['ok',$c->exec($s)];
    } catch (PDOException $e) {
        return ['err',(string) $e->errorInfo[1]];
    }
}
function fc(PDO $a): int
{
    return (int) $a->query("SELECT failure_count FROM sc3")->fetchColumn();
}
$r = [];
function rec($id, $w, $ok, $d)
{
    global $r;
    $r[] = [$id,$w,$ok ? 'PASS' : 'FAIL',$d];
    printf("[%s] %-5s %s -- %s\n", $ok ? 'PASS' : 'FAIL', $id, $w, $d);
}
$FIN = "UPDATE fl3 SET state='consumed', ended_at=NOW(3) WHERE flow_id='F1' AND state='consuming' AND consume_until > NOW()";
$FAIL = "UPDATE sc3 SET failure_count=failure_count+1 WHERE scope_id='S1'";
// L1 old design: finalize also resets scope row inside consumer tx
seed($a);
$C = conn();
$C->beginTransaction();
$C->exec($FIN);
$C->exec("UPDATE sc3 SET failure_count=0 WHERE scope_id='S1'");
[$k,$v] = tx(conn(1), $FAIL);
$C->rollBack();
rec('L1', 'old design (budget reset inside finalize) blocks concurrent failure write for the whole consumer tx', $k === 'err' && $v === '1205', "failure write=$k/$v");
// L2 lazy reset: finalize touches only the flow row
seed($a);
$C = conn();
$C->beginTransaction();
$C->exec($FIN);
[$k,$v] = tx(conn(1), $FAIL);
rec('L2', 'lazy design: failure write proceeds during consumer tx (no scope lock)', $k === 'ok' && $v === 1 && fc($a) === 4, "write=$k/$v count=" . fc($a));
$C->rollBack();
rec('L3', 'consumer rollback: nothing to reset; count keeps the committed failure', fc($a) === 4, 'count=' . fc($a));
// pending-reset application under scope lock (library op), ordered before any failure write
$APPLY = function (PDO $L) {
    $L->beginTransaction();
    $L->query("SELECT * FROM sc3 WHERE scope_id='S1' FOR UPDATE")->fetchAll();
    $n = (int) $L->query("SELECT COUNT(*) FROM fl3 f JOIN sc3 s ON s.scope_id=f.scope_id WHERE f.scope_id='S1' AND f.state='consumed' AND f.ended_at > s.reset_applied_at")->fetchColumn();
    if ($n > 0) {
        $L->exec("UPDATE sc3 SET failure_count=0, reset_applied_at=NOW(3) WHERE scope_id='S1'");
    }
    $L->commit();
    return $n;
};
seed($a);
$C = conn();
$C->beginTransaction();
$C->exec($FIN);
$C->commit();
$n = $APPLY(conn(1));
rec('L4', 'after consumer COMMIT the next library op applies the pending reset (count 0)', $n === 1 && fc($a) === 0, "pending=$n count=" . fc($a));
$n = $APPLY(conn(1));
$a->exec($FAIL);
$n2 = $APPLY(conn(1));
rec('L5', 'reset applied once: later failures are NOT erased by a stale consumed row', $n === 0 && $n2 === 0 && fc($a) === 1, "second=$n again=$n2 count=" . fc($a));
seed($a);
$C = conn();
$C->beginTransaction();
$C->exec($FIN);
$L = conn(1);
$L->beginTransaction();
$L->query("SELECT * FROM sc3 WHERE scope_id='S1' FOR UPDATE")->fetchAll();
$n = (int) $L->query("SELECT COUNT(*) FROM fl3 WHERE state='consumed'")->fetchColumn();
$L->commit();
$C->rollBack();
rec('L6', 'library op during uncommitted consumption sees no consumed row (snapshot) => no reset; rollback leaves budget intact', $n === 0 && fc($a) === 3, "seenConsumed=$n count=" . fc($a));
printf("TOTAL %d FAIL %d\n", count($r), count(array_filter($r, fn($x) => $x[2] === 'FAIL')));
file_put_contents(__DIR__ . '/results/exp3.json', json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
