<?php
/**
 * renumber_engine.php — محرك إعادة الترقيم المشترك (نسخة متوافقة مع InfinityFree)
 * لا يستخدم: TEMPORARY TABLES، SET @vars، أو أي صلاحيات خاصة
 * يعمل بـ: PHP arrays + prepared statements فقط
 */

if (!defined('ACCESS_ALLOWED')) { http_response_code(403); exit('Forbidden'); }

function renumber_types(): array {
    return [
        'RCP'   => ['label' => 'سندات القبض (RCP)',        'table' => 'receivables', 'col' => 'receipt_number',  'like' => 'RCP-%',   'date_col' => 'payment_date', 'seq_key' => 'RCP_receipts'],
        'ADV'   => ['label' => 'الدفعات تحت الحساب (ADV)',  'table' => 'receivables', 'col' => 'advance_number',  'like' => 'ADV-%',   'date_col' => 'payment_date', 'seq_key' => 'ADV_receipts'],
        'ExADV' => ['label' => 'توزيع الدفعات (ExADV)',    'table' => 'receivables', 'col' => 'receipt_number',  'like' => 'ExADV-%', 'date_col' => 'payment_date', 'seq_key' => 'ExADV_receipts'],
        'EXC'   => ['label' => 'صرف الفائض (EXC)',         'table' => 'receivables', 'col' => 'receipt_number',  'like' => 'EXC-%',   'date_col' => 'payment_date', 'seq_key' => 'EXC_receipts'],
        'REF'   => ['label' => 'المرتجعات (REF)',          'table' => 'receivables', 'col' => 'receipt_number',  'like' => 'REF-%',   'date_col' => 'payment_date', 'seq_key' => 'REF_receivables'],
        'INV'   => ['label' => 'الفواتير (INV)',           'table' => 'invoices',    'col' => 'invoice_number',  'like' => 'INV-%',   'date_col' => 'invoice_date', 'seq_key' => 'INV_invoices'],
    ];
}

function renumber_stats(PDO $pdo, string $type): ?array {
    $types = renumber_types();
    if (!isset($types[$type])) return null;
    $c = $types[$type];
    try {
        $st = $pdo->prepare("SELECT COUNT(*) AS total,
            SUM(deleted_at IS NULL) AS active_cnt, SUM(deleted_at IS NOT NULL) AS deleted_cnt,
            MIN({$c['date_col']}) AS min_date, MAX({$c['date_col']}) AS max_date,
            COALESCE(MAX(CAST(SUBSTRING_INDEX({$c['col']},'-',-1) AS UNSIGNED)),0) AS max_seq
            FROM {$c['table']} WHERE {$c['col']} LIKE ? AND deleted_at IS NULL");
        $st->execute([$c['like']]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        $st2 = $pdo->prepare("SELECT {$c['col']} FROM {$c['table']} WHERE {$c['col']} LIKE ? AND deleted_at IS NULL ORDER BY {$c['date_col']} DESC, id DESC LIMIT 1");
        $st2->execute([$c['like']]);
        $s['latest_number'] = $st2->fetchColumn() ?: '—';
        return $s;
    } catch (Exception $e) { error_log('renumber_stats: '.$e->getMessage()); return null; }
}

function renumber_execute(PDO $pdo, string $type): array {
    $types = renumber_types();
    if (!isset($types[$type])) throw new Exception('نوع غير معروف');
    $c = $types[$type];
    $year = date('Y');
    $table = $c['table'];
    $col = $c['col'];
    $dateCol = $c['date_col'];

    // (0) نسخة احتياطية
    $backupTable = 'backup_renum_' . strtolower($type) . '_' . date('Ymd_His');
    $pdo->exec("CREATE TABLE `$backupTable` AS SELECT * FROM `$table`");
    ok_backup:

    $pdo->beginTransaction();
    try {
        /* (1) بناء الخريطة في PHP */
        // الطبقة 1: النشطة من 1..N بالترتيب الزمني (تاريخ + وقت + id)
        $st = $pdo->prepare("SELECT id, {$col} AS num FROM {$table}
                             WHERE {$col} LIKE ? AND deleted_at IS NULL
                             ORDER BY {$dateCol} ASC, created_at ASC, id ASC");
        $st->execute([$c['like']]);
        $activeRows = $st->fetchAll(PDO::FETCH_ASSOC);

        // الطبقة 2: المحذوفة تكمل التسلسل (نفس الترتيب)
        $st = $pdo->prepare("SELECT id, {$col} AS num FROM {$table}
                             WHERE {$col} LIKE ? AND deleted_at IS NOT NULL
                             ORDER BY {$dateCol} ASC, created_at ASC, id ASC");
        $st->execute([$c['like']]);
        $deletedRows = $st->fetchAll(PDO::FETCH_ASSOC);

        $map = []; // [id => ['old'=>..., 'new'=>...]]
        $seq = 0;
        foreach ($activeRows as $r) { $seq++; $map[(int)$r['id']] = ['old'=>$r['num'], 'new'=>"{$type}-{$year}-".str_pad($seq,6,'0',STR_PAD_LEFT)]; }
        foreach ($deletedRows as $r) { $seq++; $map[(int)$r['id']] = ['old'=>$r['num'], 'new'=>"{$type}-{$year}-".str_pad($seq,6,'0',STR_PAD_LEFT)]; }

        if (empty($map)) throw new Exception('لا توجد سندات لإعادة ترقيمها');

        /* (2) تحرير الأرقام القديمة (يمنع تعارض UNIQUE أثناء التبديل) */
        $updTmp = $pdo->prepare("UPDATE {$table} SET {$col} = CONCAT('__RN__', id, '__') WHERE id = ?");
        foreach ($map as $id => $m) $updTmp->execute([$id]);

        /* (3) تطبيق الأرقام الجديدة + ملاحظات السطر نفسه */
        $updMain = $pdo->prepare("UPDATE {$table} SET {$col} = ?, notes = REPLACE(IFNULL(notes,''), ?, ?) WHERE id = ?");
        foreach ($map as $id => $m) {
            $updMain->execute([$m['new'], $m['old'], $m['new'], $id]);
        }

        /* (4) المراجع المتقاطعة في ملاحظات الجدولين */
        $updRefRcv = $pdo->prepare("UPDATE receivables SET notes = REPLACE(IFNULL(notes,''), ?, ?) WHERE INSTR(IFNULL(notes,''), ?) > 0");
        $updRefInv = $pdo->prepare("UPDATE invoices SET notes = REPLACE(IFNULL(notes,''), ?, ?) WHERE INSTR(IFNULL(notes,''), ?) > 0");
        foreach ($map as $m) {
            $updRefRcv->execute([$m['old'], $m['new'], $m['old']]);
            $updRefInv->execute([$m['old'], $m['new'], $m['old']]);
        }

        /* (5) خاص بكل نوع */
        $cntActive = 0; $cntDeleted = 0;
        foreach ($map as $id => $m) {
            // عدّ النشطة/المحذوفة من البيانات الأصلية
            $isDel = false;
            foreach (array_merge($activeRows, $deletedRows) as $orig) {
                if ((int)$orig['id'] === $id) { $isDel = isset($orig['deleted_at']) && $orig['deleted_at'] !== null; break; }
            }
            if ($isDel) $cntDeleted++; else $cntActive++;
        }

        if ($type === 'ADV') {
            // مؤشرات ExADV التي تشير لأرقام الدفعات المعاد ترقيمها
            $updPtr = $pdo->prepare("UPDATE receivables SET advance_number = ? WHERE advance_number = ? AND id <> ?");
            foreach ($map as $id => $m) $updPtr->execute([$m['new'], $m['old'], $id]);
        } elseif ($type !== 'INV') {
            // مزامنة جدول payments
            $selPay = $pdo->prepare("SELECT p.id, p.payment_number FROM payments p
                                     JOIN {$table} t ON p.receivable_id = t.id
                                     WHERE t.id = ? AND p.deleted_at IS NULL");
            $updPayNum = $pdo->prepare("UPDATE payments SET payment_number = ?, receipt_number = ? WHERE id = ?");
            foreach ($map as $id => $m) {
                $selPay->execute([$id]);
                foreach ($selPay->fetchAll(PDO::FETCH_ASSOC) as $prow) {
                    $pid = (int)$prow['id'];
                    // بناء رقم المزامنة الصحيح (بدون تكرار SYNC)
                    $oldSync = $prow['payment_number'];
                    if (strpos($oldSync, '__RNP__') === 0 || strpos($oldSync, 'SYNC-') === 0 || empty($oldSync)) {
                        $newSyncNum = "SYNC-{$m['new']}";
                        // تجنب تكرار payment_number (عدة دفعات لنفس السند)
                        $chkDup = $pdo->prepare("SELECT 1 FROM payments WHERE payment_number = ? AND id <> ?");
                        $chkDup->execute([$newSyncNum, $pid]);
                        if ($chkDup->fetch()) {
                            $newSyncNum = "SYNC-{$m['new']}-{$pid}";
                        }
                    } else {
                        $newSyncNum = $oldSync; // أرقام مخصصة تبقى كما هي
                    }
                    $updPayNum->execute([$newSyncNum, $m['new'], $pid]);
                }
            }
        } else {
            // الفواتير: مزامنة رقم الفاتورة في payments + receivables.invoice_number
            $updPayInv = $pdo->prepare("UPDATE payments SET invoice_number = ? WHERE invoice_id = ? AND invoice_number <> ?");
            $updRcvInv = $pdo->prepare("UPDATE receivables SET invoice_number = ? WHERE invoice_id = ? AND (invoice_number IS NULL OR invoice_number <> ?)");
            foreach ($map as $id => $m) {
                $updPayInv->execute([$m['new'], $id, $m['new']]);
                $updRcvInv->execute([$m['new'], $id, $m['new']]);
            }
        }

        // (6) مزامنة العداد السنوي
        $total = count($map);
        $pdo->prepare("INSERT IGNORE INTO invoice_number_sequence (table_name, year, last_number) VALUES (?, ?, 0)")
            ->execute([$c['seq_key'], $year]);
        $pdo->prepare("UPDATE invoice_number_sequence SET last_number = ? WHERE table_name = ? AND year = ?")
            ->execute([$total, $c['seq_key'], $year]);

        $firstNum = "{$type}-{$year}-000001";
        $lastNum = "{$type}-{$year}-" . str_pad($total, 6, '0', STR_PAD_LEFT);

        $pdo->commit();

        logAudit($pdo, 'UPDATE', $table, 0, null, [
            'action'=>'renumber_vouchers','type'=>$type,
            'total_renumbered'=>$total,'active'=>$cntActive,'deleted'=>$cntDeleted,
            'first'=>$firstNum,'last'=>$lastNum,'backup_table'=>$backupTable,
        ]);

        return [
            'total'=>$total, 'active'=>$cntActive, 'deleted'=>$cntDeleted,
            'first'=>$firstNum, 'last'=>$lastNum, 'backup'=>$backupTable,
        ];
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function ok_backup() {}
