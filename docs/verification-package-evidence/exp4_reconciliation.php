<?php

declare(strict_types=1);
// exp4 — v19 review items F19-01/02/03/05 against a real MariaDB (port 33907). Not production code.
// Lazy budget reset by monotonic "budget mark" (not by time), slot/lifecycle invariant as a DB CHECK,
// lease expiry inside startFlow, purge guard, and a model of the cache-population race (no Redis involved).

function conn(int $w = 1): PDO
{
    $p = new PDO('mysql:host=127.0.0.1;port=33907;dbname=m1;charset=utf8mb4', 'root', 'm1test', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $p->exec("SET SESSION innodb_lock_wait_timeout = $w");
    return $p;
}
$a = conn();
foreach (['flows4', 'scopes4'] as $t) {
    $a->exec("DROP TABLE IF EXISTS $t");
}
$a->exec("CREATE TABLE scopes4 (
  scope_id VARCHAR(32) PRIMARY KEY,
  failure_total BIGINT NOT NULL DEFAULT 0,
  failure_base BIGINT NOT NULL DEFAULT 0,
  window_started DATETIME(3) NULL
) ENGINE=InnoDB");
// live <=> slot held: the lifecycle invariant enforced by the database itself.
$a->exec("CREATE TABLE flows4 (
  flow_id VARCHAR(32) PRIMARY KEY, scope_id VARCHAR(32) NOT NULL, state VARCHAR(24) NOT NULL,
  active_slot TINYINT NULL, consume_token VARCHAR(32) NULL, consume_until DATETIME NULL,
  expires_at DATETIME NOT NULL DEFAULT '2099-01-01', ended_at DATETIME(3) NULL, budget_mark BIGINT NULL,
  UNIQUE KEY uq_slot (scope_id, active_slot), KEY k_state (state, ended_at),
  CONSTRAINT ck_slot CHECK ((state IN ('open','active','consuming')) = (active_slot IS NOT NULL))
) ENGINE=InnoDB");

$results = [];
function rec(string $id, string $what, bool $ok, string $d = ''): void
{
    global $results;
    $results[] = [$id, $what, $ok ? 'PASS' : 'FAIL', $d];
    printf("[%s] %-6s %s%s\n", $ok ? 'PASS' : 'FAIL', $id, $what, $d ? " -- $d" : '');
}
function x(PDO $c, string $sql): array
{
    try {
        return ['ok', $c->exec($sql)];
    } catch (PDOException $e) {
        return ['err', (string) $e->errorInfo[1]];
    }
}
function seed(PDO $a): void
{
    $a->exec('DELETE FROM flows4');
    $a->exec('DELETE FROM scopes4');
    $a->exec("INSERT INTO scopes4 (scope_id, failure_total, failure_base) VALUES ('S1', 3, 0)");
}
function eff(PDO $a): int
{
    return (int) $a->query("SELECT failure_total - failure_base FROM scopes4 WHERE scope_id='S1'")->fetchColumn();
}
function st(PDO $a, string $id): string
{
    $r = $a->query("SELECT state FROM flows4 WHERE flow_id='$id'")->fetchColumn();
    return $r === false ? '<gone>' : (string) $r;
}
// reserve (verify success, library tx, scope lock held): records the monotonic mark = failure_total NOW.
function reserve(PDO $a, string $id, string $until = '2099-01-01'): void
{
    $a->exec("INSERT INTO flows4 (flow_id,scope_id,state,active_slot) VALUES ('$id','S1','active',1)");
    $a->beginTransaction();
    $a->query("SELECT 1 FROM scopes4 WHERE scope_id='S1' FOR UPDATE")->fetchAll();
    $a->exec("UPDATE flows4 SET state='consuming', consume_token='T-$id', consume_until='$until',
              budget_mark=(SELECT failure_total FROM scopes4 WHERE scope_id='S1') WHERE flow_id='$id'");
    $a->commit();
}
function fin(string $id): string
{
    return "UPDATE flows4 SET state='consumed', active_slot=NULL, ended_at=NOW(3)
            WHERE flow_id='$id' AND state='consuming' AND consume_token='T-$id' AND consume_until > NOW() AND expires_at > NOW()";
}
const FAILURE = "UPDATE scopes4 SET failure_total = failure_total + 1 WHERE scope_id='S1'";
// pending reset: monotone, idempotent, time-free
function applyPending(PDO $L): void
{
    $L->beginTransaction();
    $L->query("SELECT 1 FROM scopes4 WHERE scope_id='S1' FOR UPDATE")->fetchAll();
    $m = $L->query("SELECT MAX(budget_mark) FROM flows4 WHERE scope_id='S1' AND state='consumed'")->fetchColumn();
    if ($m !== null && (int) $m > 0) {
        $L->exec("UPDATE scopes4 SET failure_base = GREATEST(failure_base, $m),
                  window_started = IF(failure_total > GREATEST(failure_base, $m), NOW(3), NULL) WHERE scope_id='S1'");
    }
    $L->commit();
}

// ---------- F19-01: the exact race the review named ----------
// V (library tx, failed attempt) reads state BEFORE the consumer commits, writes its failure AFTER the commit.
function interleave(PDO $a): void
{
    seed($a);
    reserve($a, 'F1');                        // total=3, mark=3
    $V = conn(3);
    $V->beginTransaction();
    $V->query("SELECT 1 FROM scopes4 WHERE scope_id='S1' FOR UPDATE")->fetchAll();
    $V->query("SELECT state FROM flows4 WHERE flow_id='F1'")->fetchColumn();   // V sees 'consuming'
    $C = conn();
    $C->beginTransaction();
    $C->exec(fin('F1'));
    $C->commit();    // consumption commits in between
    $V->exec(FAILURE);
    $V->commit();                                            // failure recorded AFTER the commit
}
interleave($a);
applyPending(conn(1));
rec('f01a', 'mark-based reset: failure recorded after consumption commit is NOT lost (effective=1)', eff($a) === 1, 'effective=' . eff($a));
// negative control (real run): a time/ended_at based reset clears everything once it sees a newer consumed flow
interleave($a);
$a->exec("UPDATE scopes4 SET failure_base = failure_total WHERE scope_id='S1' AND EXISTS (SELECT 1 FROM flows4 WHERE scope_id='S1' AND state='consumed')");
rec('f01b', 'negative control: the time-based reset erases the post-commit failure (effective=0)', eff($a) === 0, 'effective=' . eff($a));
// failures between reservation and consumption commit are kept (conservative)
seed($a);
reserve($a, 'F2');
$a->exec(FAILURE);
$a->exec(FAILURE);
$C = conn();
$C->beginTransaction();
$C->exec(fin('F2'));
$C->commit();
applyPending(conn(1));
rec('f01c', 'failures between reservation and commit stay counted (3 old cleared, 2 new kept)', eff($a) === 2, 'effective=' . eff($a));
// idempotence + monotonicity
applyPending(conn(1));
applyPending(conn(1));
rec('f01d', 'applying the pending reset repeatedly changes nothing', eff($a) === 2, 'effective=' . eff($a));
// consumer rollback: nothing consumed, nothing reset
seed($a);
reserve($a, 'F3');
$C = conn();
$C->beginTransaction();
$C->exec(fin('F3'));
$C->rollBack();
applyPending(conn(1));
rec('f01e', 'consumer rollback: budget untouched', eff($a) === 3 && st($a, 'F3') === 'consuming', 'effective=' . eff($a));
// release (active again) then a later consumption of the same flow
x(conn(1), "UPDATE flows4 SET state='active', consume_token=NULL, consume_until=NULL WHERE flow_id='F3' AND state='consuming'");
$a->exec(FAILURE);                                  // total=4
$a->beginTransaction();
$a->query("SELECT 1 FROM scopes4 WHERE scope_id='S1' FOR UPDATE")->fetchAll();
$a->exec("UPDATE flows4 SET state='consuming', consume_token='T-F3', consume_until='2099-01-01', budget_mark=(SELECT failure_total FROM scopes4 WHERE scope_id='S1') WHERE flow_id='F3'");
$a->commit();
$C = conn();
$C->beginTransaction();
$C->exec(fin('F3'));
$C->commit();
applyPending(conn(1));
rec('f01f', 'release then re-verify: the mark is taken at the SECOND reservation (failures in between cleared)', eff($a) === 0, 'effective=' . eff($a));
// window: reset clears the window only when no residual failures
rec('f01g', 'window cleared when nothing is left', $a->query("SELECT window_started FROM scopes4")->fetchColumn() === null, '');
// reset does not block consumer-held rows: consumer holding finalize does not block failure writes (no scope lock)
seed($a);
reserve($a, 'F4');
$C = conn();
$C->beginTransaction();
$C->exec(fin('F4'));
[$k, $v] = x(conn(1), FAILURE);
$C->rollBack();
rec('f01h', 'failure write proceeds while the consumer tx holds the finalized flow row', $k === 'ok' && eff($a) === 4, "write=$k/$v");

// ---------- F19-05: purge must not delete a consumed row before its pending reset is applied ----------
$PURGE_IDS = "SELECT f.flow_id FROM flows4 f
   WHERE f.state IN ('consumed','consume_unconfirmed','expired','exhausted','superseded','invalidated','released')
     AND f.ended_at < NOW(3) + INTERVAL 1 DAY
     AND (f.state <> 'consumed' OR f.budget_mark IS NULL
          OR f.budget_mark <= (SELECT s.failure_base FROM scopes4 s WHERE s.scope_id = f.scope_id))
   ORDER BY f.ended_at LIMIT 100 FOR UPDATE SKIP LOCKED";
function purge(string $sql): array
{
    $P = conn(1);
    $P->beginTransaction();
    $ids = $P->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $i) {
        $P->exec("DELETE FROM flows4 WHERE flow_id='$i'");
    }
    $P->commit();
    return $ids;
}
seed($a);
reserve($a, 'F5');
$C = conn();
$C->beginTransaction();
$C->exec(fin('F5'));
$C->commit();
$ids = purge($PURGE_IDS);
rec('f05a', 'purge skips a consumed flow whose reset is still pending', $ids === [] && st($a, 'F5') === 'consumed', 'purged=' . json_encode($ids));
applyPending(conn(1));
$ids = purge($PURGE_IDS);
rec('f05b', 'after the reset is applied the consumed row becomes purgeable', $ids === ['F5'] && st($a, 'F5') === '<gone>', 'purged=' . json_encode($ids));
seed($a);
$a->exec("INSERT INTO flows4 (flow_id,scope_id,state,ended_at) VALUES ('OLDX','S1','expired',NOW(3))");
rec('f05c', 'other terminal states are purgeable without a mark', purge($PURGE_IDS) === ['OLDX'], '');
// purge never blocks on a flow row locked by a consumer
seed($a);
reserve($a, 'F6');
$C = conn();
$C->beginTransaction();
$C->exec(fin('F6'));
$t = microtime(true);
$ids = purge($PURGE_IDS);
$dt = round(microtime(true) - $t, 2);
$C->rollBack();
rec('f05d', 'purge does not wait on consumer-locked rows (SKIP LOCKED)', $dt < 0.5 && $ids === [], "elapsed={$dt}s purged=" . json_encode($ids));

// ---------- F19-02: slot/lifecycle invariant for every transition (DB CHECK) ----------
seed($a);
$a->exec("INSERT INTO flows4 (flow_id,scope_id,state,active_slot) VALUES ('L1','S1','open',1)");
$ok = [];
$ok[] = ['open->active', "UPDATE flows4 SET state='active' WHERE flow_id='L1'", true];
$ok[] = ['active->consuming (reserve)', "UPDATE flows4 SET state='consuming', consume_token='T-L1', consume_until='2099-01-01' WHERE flow_id='L1'", true];
$ok[] = ['consuming->active (release) keeps slot', "UPDATE flows4 SET state='active', consume_token=NULL, consume_until=NULL WHERE flow_id='L1'", true];
$ok[] = ['active->consuming again', "UPDATE flows4 SET state='consuming', consume_token='T2', consume_until='2099-01-01' WHERE flow_id='L1'", true];
$ok[] = ['consuming->consumed frees slot', "UPDATE flows4 SET state='consumed', active_slot=NULL, ended_at=NOW(3) WHERE flow_id='L1'", true];
foreach ($ok as [$n, $sql, $expect]) {
    [$k] = x($a, $sql);
    rec('f02-' . substr(md5($n), 0, 4), "transition $n accepted by CHECK", $k === 'ok', '');
}
$bad = [
    ['release that frees the slot (forbidden by owner)', "INSERT INTO flows4 (flow_id,scope_id,state,active_slot) VALUES ('B1','S1','active',NULL)"],
    ['terminal state that keeps the slot', "INSERT INTO flows4 (flow_id,scope_id,state,active_slot) VALUES ('B2','S1','consumed',1)"],
    ['consuming without a slot', "INSERT INTO flows4 (flow_id,scope_id,state,active_slot) VALUES ('B3','S1','consuming',NULL)"],
];
foreach ($bad as [$n, $sql]) {
    [$k, $c] = x($a, $sql);
    rec('f02-' . substr(md5($n), 0, 4), "CHECK rejects: $n", $k === 'err' && $c === '4025', "code=$c");
}
seed($a);
reserve($a, 'L2');
[$k, $c] = x($a, "UPDATE flows4 SET state='active', active_slot=NULL WHERE flow_id='L2'");
rec('f02-rel', 'a buggy release that also frees the slot is rejected by the database', $k === 'err' && $c === '4025', "code=$c");
[$k, $c] = x($a, "UPDATE flows4 SET state='consume_unconfirmed', active_slot=NULL, ended_at=NOW(3) WHERE flow_id='L2'");
rec('f02-exp', 'lease expiry to a terminal state must free the slot (accepted together)', $k === 'ok', "code=$c");
rec('f02-new', 'after the terminal transition a new live flow can take the slot', x($a, "INSERT INTO flows4 (flow_id,scope_id,state,active_slot) VALUES ('N1','S1','open',1)")[0] === 'ok', '');

// ---------- F19-02: bounded reservation — startFlow expires an overdue lease itself ----------
$START = function (PDO $L, string $newId): string {
    $L->beginTransaction();
    $L->query("SELECT 1 FROM scopes4 WHERE scope_id='S1' FOR UPDATE")->fetchAll();
    $ids = $L->query("SELECT flow_id FROM flows4 WHERE scope_id='S1' AND state='consuming' AND (consume_until <= NOW() OR expires_at <= NOW()) FOR UPDATE SKIP LOCKED")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $i) {
        $L->exec("UPDATE flows4 SET state='consume_unconfirmed', active_slot=NULL, ended_at=NOW(3) WHERE flow_id='$i'");
    }
    try {
        $L->exec("INSERT INTO flows4 (flow_id,scope_id,state,active_slot) VALUES ('$newId','S1','open',1)");
        $r = 'Started';
    } catch (PDOException $e) {
        $r = $e->errorInfo[1] === 1062 ? 'AlreadyActive' : 'err' . $e->errorInfo[1];
    }
    $L->commit();
    return $r;
};
seed($a);
reserve($a, 'D1', date('Y-m-d H:i:s', time() + 2));
$r1 = $START(conn(1), 'N1');
sleep(3);
$r2 = $START(conn(1), 'N2');
rec('f02-lease', 'live lease blocks startFlow (AlreadyActive); after expiry startFlow itself frees it and starts', $r1 === 'AlreadyActive' && $r2 === 'Started' && st($a, 'D1') === 'consume_unconfirmed', "before=$r1 after=$r2 D1=" . st($a, 'D1'));
seed($a);
reserve($a, 'D2', date('Y-m-d H:i:s', time() + 2));
$C = conn();
$C->beginTransaction();
$C->exec(fin('D2'));
sleep(3);   // finalized before expiry, still uncommitted after
$r = $START(conn(1), 'N3');
$C->commit();
rec('f02-lock', 'overdue lease whose finalize is uncommitted: the slot insert WAITS on the uncommitted slot release (1205), never starts a 2nd live flow; library maps this to AlreadyActive/busy; then consumed', $r === 'err1205' && st($a, 'D2') === 'consumed' && (int) $a->query("SELECT COUNT(*) FROM flows4 WHERE flow_id='N3'")->fetchColumn() === 0, "startFlow=$r D2=" . st($a, 'D2'));
seed($a);
$a->exec("INSERT INTO flows4 (flow_id,scope_id,state,active_slot,consume_token,consume_until,expires_at) VALUES ('D3','S1','consuming',1,'T-D3','2099-01-01',NOW() - INTERVAL 1 SECOND)");
$C = conn();
$C->beginTransaction();
$n = $C->exec(fin('D3'));
$C->rollBack();
rec('f02-exp2', 'finalize is refused after the flow itself expired (expires_at guard)', $n === 0, "rows=$n");

// ---------- F19-03: cache population race and composite actor identity (MODEL ONLY, no Redis) ----------
final class ModelCache
{
    /** @var array<string,string> */ public array $data = [];
    /** @var array<string,int> */ private array $gen = [];
    public static function key(string $type, string $id): string
    {
        return 'v1:' . strlen($type) . ':' . $type . ':' . strlen($id) . ':' . $id;
    }
    public function begin(string $k): int
    {
        return $this->gen[$k] ?? 0;
    }
    public function putIfGeneration(string $k, int $g, string $v, string $purpose): bool
    {
        if (($this->gen[$k] ?? 0) !== $g) {
            return false;
        }   // atomic compare-and-set in a real adapter (Lua/WATCH)
        $this->data[$k . '|' . $purpose] = $v;
        return true;
    }
    public function putNaive(string $k, string $v, string $purpose): void
    {
        $this->data[$k . '|' . $purpose] = $v;
    }
    public function invalidateActor(string $k): void
    {
        $this->gen[$k] = ($this->gen[$k] ?? 0) + 1;
        foreach (array_keys($this->data) as $dk) {
            if (str_starts_with($dk, $k . '|')) {
                unset($this->data[$dk]);
            }
        }
    }
}
$c = new ModelCache();
$k = ModelCache::key('admin', '12');
// Reader begins, reads DB (state S1) ... erase happens ... reader writes
$g = $c->begin($k);
$c->invalidateActor($k);                 // eraseActor: DB rows gone, cache invalidated (generation bumped)
$naive = new ModelCache();
$naive->putNaive($k, 'S1', 'email_verification');
$naive->invalidateActor($k);
$naive->putNaive($k, 'S1', 'email_verification');
rec('f03a', 'negative control: naive put after erase resurrects the entry', count($naive->data) === 1, '');
$accepted = $c->putIfGeneration($k, $g, 'S1', 'email_verification');
rec('f03b', 'generation-checked put started before erase is rejected; nothing resurrected', $accepted === false && $c->data === [], 'accepted=' . var_export($accepted, true));
$g2 = $c->begin($k);
$ok2 = $c->putIfGeneration($k, $g2, 'S2', 'email_verification');
rec('f03c', 'a read that began after the erase may populate again', $ok2 === true, '');
// composite identity: (admin,12) vs (user,12) vs (admin,123) vs delimiter games
$keys = [];
foreach (['admin', 'user', 'a', 'a_b'] as $t) {
    foreach (['12', '123', 'b:c', 'b', 'c:b'] as $i) {
        $keys[ModelCache::key($t, $i)] = true;
    }
}
rec('f03d', 'composite keys are collision-free across type/id combinations (20 distinct)', count($keys) === 20, 'distinct=' . count($keys));
$c = new ModelCache();
foreach ([['admin', '12'], ['user', '12'], ['admin', '123']] as [$t, $i]) {
    $kk = ModelCache::key($t, $i);
    $c->putIfGeneration($kk, $c->begin($kk), 'v', 'p1');
    $c->putIfGeneration($kk, $c->begin($kk), 'v', 'p2');
}
$c->invalidateActor(ModelCache::key('admin', '12'));
rec('f03e', 'erasing (admin,12) removes all its purposes and touches no other actor', count($c->data) === 4, 'left=' . count($c->data));

$fail = array_filter($results, static fn($r) => $r[2] === 'FAIL');
printf("\nTOTAL %d, FAIL %d\n", count($results), count($fail));
file_put_contents(__DIR__ . '/results/exp4.json', json_encode($results, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
