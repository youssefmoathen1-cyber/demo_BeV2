<?php
/**
 * إقفال الحركة المالية لصندوق اليومية
 * يحسب المتوقع من السجلات المعتمدة فقط، ويقارنه بالعدّ الفعلي، ويقفل اليوم بسجل موثّق.
 * الإقفال لا يعدّل الحركات المالية؛ أي حركة بعد الإقفال تُرصد كتنبيه في المراقبة.
 */

function mmcCashClosingStatusLabel($status) {
    return match ($status) {
        'DRAFT'    => 'مسودة',
        'REVIEWED' => 'تحت المراجعة',
        'CLOSED'   => 'مُقفَل',
        'REOPENED' => 'مُعاد فتحه',
        default    => $status,
    };
}

/** المتوقع في يوم معيّن، مجمّعاً بالعملة وطريقة الدفع */
function mmcCashClosingExpected($pdo, $date) {
    $lines = [];
    $add = static function ($direction, $currency, $method, $amount, $usd) use (&$lines) {
        $currency = strtoupper(trim((string)$currency)) ?: 'USD';
        $method = strtoupper(trim((string)$method)) ?: 'CASH';
        $key = $direction . '|' . $currency . '|' . $method;
        if (!isset($lines[$key])) {
            $lines[$key] = [
                'direction' => $direction, 'currency' => $currency, 'payment_method' => $method,
                'expected_amount' => 0.0, 'expected_usd' => 0.0,
            ];
        }
        $lines[$key]['expected_amount'] += (float)$amount;
        $lines[$key]['expected_usd'] += (float)$usd;
    };

    // وارد: سندات القبض والتحصيل تحت الحساب، باستثناء توزيعات الرصيد وسندات العكس
    $sql = "
        SELECT COALESCE(r.paid_currency,'USD') currency, COALESCE(pm.method_code,'CASH') method,
               SUM(r.amount_paid) amount, SUM(r.amount_in_usd) usd
        FROM receivables r
        LEFT JOIN payment_methods pm ON pm.id = r.method_id
        WHERE DATE(r.payment_date)=? AND r.deleted_at IS NULL AND r.status='COMPLETED'
          AND r.transaction_type IN ('PAYMENT','ADVANCE')
          AND r.id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL)
          AND r.id NOT IN (SELECT reversal_receipt_id FROM patient_credit_consumptions WHERE reversal_receipt_id IS NOT NULL)
        GROUP BY currency, method";
    $st = $pdo->prepare($sql); $st->execute([$date]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $add('IN', $r['currency'], $r['method'], $r['amount'], $r['usd']);
    }

    // صادر: مستردات/فوائض الفواتير (القيم قد تكون سالبة تاريخيًا → نأخذ القيمة المطلقة)
    $sql = "
        SELECT COALESCE(r.paid_currency,'USD') currency, COALESCE(pm.method_code,'CASH') method,
               SUM(ABS(r.amount_paid)) amount, SUM(ABS(r.amount_in_usd)) usd
        FROM receivables r
        LEFT JOIN payment_methods pm ON pm.id = r.method_id
        WHERE DATE(r.payment_date)=? AND r.deleted_at IS NULL AND r.status='COMPLETED'
          AND r.transaction_type IN ('REFUND','EXCHANGE_OUT')
          AND r.id NOT IN (SELECT reversal_receipt_id FROM patient_credit_consumptions WHERE reversal_receipt_id IS NOT NULL)
        GROUP BY currency, method";
    $st = $pdo->prepare($sql); $st->execute([$date]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $add('OUT', $r['currency'], $r['method'], $r['amount'], $r['usd']);

    // صادر: المصاريف التشغيلية المعتمدة
    $sql = "
        SELECT COALESCE(currency,'USD') currency, COALESCE(payment_method,'CASH') method,
               SUM(amount) amount, SUM(amount_in_base_currency) usd
        FROM operating_expenses
        WHERE expense_date=? AND deleted_at IS NULL AND approval_status='APPROVED'
        GROUP BY currency, method";
    $st = $pdo->prepare($sql); $st->execute([$date]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $add('OUT', $r['currency'], $r['method'], $r['amount'], $r['usd']);

    // صادر: المدفوعات (موردون/رواتب/أخرى) — نستبعد EXPENSE لتجنب الازدواج مع المصاريف التشغيلية
    $sql = "
        SELECT COALESCE(currency,'USD') currency, COALESCE(payment_method,'CASH') method,
               SUM(amount) amount, SUM(amount_in_base_currency) usd
        FROM payments
        WHERE DATE(payment_date)=? AND deleted_at IS NULL AND direction='OUTGOING'
          AND status='COMPLETED' AND (source_type IS NULL OR source_type!='EXPENSE')
        GROUP BY currency, method";
    $st = $pdo->prepare($sql); $st->execute([$date]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $add('OUT', $r['currency'], $r['method'], $r['amount'], $r['usd']);

    $in = 0.0; $out = 0.0;
    foreach ($lines as $k => $v) {
        $lines[$k]['expected_amount'] = round($v['expected_amount'], 4);
        $lines[$k]['expected_usd'] = round($v['expected_usd'], 4);
        if ($v['direction'] === 'IN') $in += $v['expected_usd']; else $out += $v['expected_usd'];
    }
    usort($lines, static function ($a, $b) {
        return [$a['direction'], $a['currency'], $a['payment_method']]
           <=> [$b['direction'], $b['currency'], $b['payment_method']];
    });

    return [
        'lines' => array_values($lines),
        'expected_in' => round($in, 4),
        'expected_out' => round($out, 4),
        'expected_net' => round($in - $out, 4),
    ];
}

/** الرصيد الافتتاحي = رصيد آخر يوم مُقفَل قبل التاريخ */
function mmcCashOpeningBalance($pdo, $date) {
    $st = $pdo->prepare("SELECT closing_balance FROM cash_closings
        WHERE status='CLOSED' AND deleted_at IS NULL AND closing_date < ? ORDER BY closing_date DESC LIMIT 1");
    $st->execute([$date]);
    return round((float)$st->fetchColumn(), 4);
}

function mmcCashClosingGet($pdo, $date, $id = 0) {
    if ($id) {
        $st = $pdo->prepare("SELECT * FROM cash_closings WHERE id=? AND deleted_at IS NULL");
        $st->execute([(int)$id]);
    } else {
        $st = $pdo->prepare("SELECT * FROM cash_closings WHERE closing_date=? AND deleted_at IS NULL");
        $st->execute([$date]);
    }
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $ls = $pdo->prepare("SELECT * FROM cash_closing_lines WHERE closing_id=? ORDER BY direction DESC, currency, payment_method");
    $ls->execute([(int)$row['id']]);
    $row['lines'] = $ls->fetchAll(PDO::FETCH_ASSOC);
    return $row;
}

/** إنشاء/تحديث سجل الإقفال + إعادة حساب المتوقع مع الحفاظ على العدّ الفعلي */
function mmcCashClosingSave($pdo, $date, $postedLines, $notes, $reason, $userId) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)) throw new RuntimeException('تاريخ غير صالح');
    $row = mmcCashClosingGet($pdo, $date);
    if ($row && $row['status'] === 'CLOSED') throw new RuntimeException('اليوم مُقفَل — يجب إعادة فتحه بالصلاحية قبل التعديل');

    $pdo->beginTransaction();
    try {
        if (!$row) {
            $opening = mmcCashOpeningBalance($pdo, $date);
            $pdo->prepare("INSERT INTO cash_closings (closing_date, status, opening_balance, created_by, created_at)
                VALUES (?,'DRAFT',?,?,NOW())")->execute([$date, $opening, (int)$userId]);
            $closingId = (int)$pdo->lastInsertId();
        } else {
            $closingId = (int)$row['id'];
        }

        $expected = mmcCashClosingExpected($pdo, $date);
        $countedByKey = [];
        foreach ((array)$postedLines as $line) {
            $key = ($line['direction'] ?? '') . '|' . strtoupper(trim((string)($line['currency'] ?? '')))
                 . '|' . strtoupper(trim((string)($line['payment_method'] ?? '')));
            $countedByKey[$key] = [
                'counted' => ($line['counted_amount'] ?? '') === '' ? null : (float)$line['counted_amount'],
                'notes' => $line['notes'] ?? null,
            ];
        }

        // حذف التفاصيل التي لم تعد متوقعة، وتحديث/إضافة الباقي
        $keys = [];
        $upd = $pdo->prepare("UPDATE cash_closing_lines SET counted_amount=?, variance=?, notes=? WHERE id=?");
        $ins = $pdo->prepare("INSERT INTO cash_closing_lines
            (closing_id, direction, currency, payment_method, expected_amount, counted_amount, variance, notes)
            VALUES (?,?,?,?,?,?,?,?)");
        $existing = [];
        foreach ($pdo->query("SELECT * FROM cash_closing_lines WHERE closing_id=$closingId")->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $existing[$l['direction'] . '|' . $l['currency'] . '|' . $l['payment_method']] = $l;
        }
        foreach ($expected['lines'] as $l) {
            $key = $l['direction'] . '|' . $l['currency'] . '|' . $l['payment_method'];
            $keys[] = $key;
            $counted = $countedByKey[$key]['counted'] ?? null;
            $variance = $counted === null ? 0 : round($counted - $l['expected_amount'], 4);
            $ln = $existing[$key] ?? null;
            if ($ln) {
                $upd->execute([$counted, $variance, $countedByKey[$key]['notes'] ?? null, (int)$ln['id']]);
            } else {
                $ins->execute([$closingId, $l['direction'], $l['currency'], $l['payment_method'],
                    $l['expected_amount'], $counted, $variance, $countedByKey[$key]['notes'] ?? null]);
            }
        }
        if ($keys) {
            $ph = implode(',', array_fill(0, count($keys), '?'));
            $parts = [];
            foreach ($keys as $k) {
                [$d, $c, $m] = explode('|', $k);
                $parts[] = "(direction=" . $pdo->quote($d) . " AND currency=" . $pdo->quote($c)
                         . " AND payment_method=" . $pdo->quote($m) . ")";
            }
            $pdo->exec("DELETE FROM cash_closing_lines WHERE closing_id=$closingId AND NOT (" . implode(' OR ', $parts) . ")");
        } else {
            $pdo->exec("DELETE FROM cash_closing_lines WHERE closing_id=$closingId");
        }

        // إجمالي العدّ بالعملة الأساسية — نستخدم نفس معامل التحويل المخزَّن في الحركات
        // (expected_usd / expected_amount) فلا نعتمد على سعر صرف لاحق قد يختلف.
        $countedUsd = 0.0;
        $st = $pdo->prepare("SELECT * FROM cash_closing_lines WHERE closing_id=?");
        $st->execute([$closingId]);
        $expectedRates = [];
        foreach ($expected['lines'] as $l) {
            $k = $l['direction'] . '|' . $l['currency'] . '|' . $l['payment_method'];
            $expectedRates[$k] = ($l['expected_amount'] != 0)
                ? $l['expected_usd'] / $l['expected_amount'] : 1.0;
        }
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            if ($l['counted_amount'] === null) continue;
            $k = $l['direction'] . '|' . $l['currency'] . '|' . $l['payment_method'];
            $rate = $expectedRates[$k] ?? 1.0;
            $usd = (float)$l['counted_amount'] * $rate;
            $countedUsd += $l['direction'] === 'IN' ? $usd : -$usd;
        }
        $variance = round($countedUsd - $expected['expected_net'], 4);

        $pdo->prepare("UPDATE cash_closings SET expected_in=?, expected_out=?, expected_net=?, counted_total=?,
            variance=?, closing_balance=?, notes=?, discrepancy_reason=?, updated_by=?, updated_at=NOW() WHERE id=?")
            ->execute([$expected['expected_in'], $expected['expected_out'], $expected['expected_net'],
                       round($countedUsd, 4), $variance, round($countedUsd, 4),
                       $notes ?: null, $reason ?: null, (int)$userId, $closingId]);

        if (function_exists('logAudit')) {
            logAudit($pdo, 'CASH_CLOSING_SAVE', 'cash_closings', $closingId, null,
                ['date' => $date, 'variance' => $variance]);
        }
        $pdo->commit();
        return ['success' => true, 'id' => $closingId, 'variance' => $variance];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** تغيير حالة الإقفال: مراجعة → إقفال → إعادة فتح (للمدير فقط) */
function mmcCashClosingStatus($pdo, $date, $newStatus, $userId, $reason = '') {
    $row = mmcCashClosingGet($pdo, $date);
    if (!$row) throw new RuntimeException('لا يوجد سجل إقفال لهذا اليوم');
    $status = $row['status'];
    $allowed = [
        'DRAFT'    => ['REVIEWED'],
        'REVIEWED' => ['CLOSED', 'DRAFT'],
        'REOPENED' => ['REVIEWED'],
        'CLOSED'   => ['REOPENED'],
    ];
    if (!in_array($newStatus, $allowed[$status] ?? [], true)) {
        throw new RuntimeException('انتقال الحالة غير مسموح من ' . mmcCashClosingStatusLabel($status));
    }
    if ($newStatus === 'CLOSED' && abs((float)$row['variance']) > 0.01 && trim((string)$reason) === '') {
        throw new RuntimeException('يوجد فرق في العدّ — يجب إدخال سبب الفرق قبل الإقفال');
    }
    if ($newStatus === 'REOPENED') {
        if (!function_exists('isAdminUser') || !isAdminUser()) {
            throw new RuntimeException('إعادة فتح اليوم مقصورة على مدير النظام');
        }
        if (trim((string)$reason) === '') throw new RuntimeException('سبب إعادة الفتح مطلوب');
    }

    $pdo->beginTransaction();
    try {
        $extra = ''; $vals = [];
        if ($newStatus === 'REVIEWED') { $extra = ', reviewed_by=?, reviewed_at=NOW()'; $vals[] = (int)$userId; }
        if ($newStatus === 'CLOSED')   { $extra = ', closed_by=?, closed_at=NOW(), reopened_by=NULL, reopened_at=NULL, reopen_reason=NULL'; $vals[] = (int)$userId; }
        if ($newStatus === 'REOPENED') { $extra = ', reopened_by=?, reopened_at=NOW(), reopen_reason=?'; $vals[] = (int)$userId; $vals[] = $reason; }
        if ($newStatus === 'DRAFT')    { $extra = ', reviewed_by=NULL, reviewed_at=NULL'; }
        $sql = "UPDATE cash_closings SET status=?, updated_by=?, updated_at=NOW() $extra WHERE id=?";
        $st = $pdo->prepare($sql);
        $st->execute(array_merge([$newStatus, (int)$userId], $vals, [(int)$row['id']]));
        if (function_exists('logAudit')) {
            logAudit($pdo, 'CASH_CLOSING_' . $newStatus, 'cash_closings', (int)$row['id'], null,
                ['date' => $date, 'reason' => $reason]);
        }
        $pdo->commit();
        return ['success' => true, 'status' => $newStatus];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** آخر سجلات الإقفال */
function mmcCashClosingHistory($pdo, $limit = 30) {
    $limit = max(1, min(100, (int)$limit));
    return $pdo->query("SELECT c.*, u.full_name AS closed_by_name FROM cash_closings c
        LEFT JOIN users u ON u.id=c.closed_by
        WHERE c.deleted_at IS NULL ORDER BY c.closing_date DESC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
}
