<?php
/**
 * نظام المراقبة المالية — طبقة الفحوص والتخزين
 * يقرأ من الجداول المصدرية فقط؛ لا يعدّل أي سجل مالي. أي تصحيح يتم بسند معتمد.
 * النتائج تُخزَّن في financial_monitor_runs / financial_monitor_findings.
 */

function mmcMonitorSetting($key, $default = null) {
    if (!function_exists('getSystemSetting')) return $default;
    $v = getSystemSetting($key, 'financial', $default);
    return $v === null || $v === '' ? $default : $v;
}

/** بناء نتيجة موحّدة بمفتاح تكرار مستقر */
function mmcMonitorFinding($rule, $severity, $entityType, $entityId, $title, $expected = '', $actual = '', $diff = null, $details = [], $ref = '') {
    if (!in_array($severity, ['INFO', 'WARN', 'HIGH', 'CRITICAL'], true)) $severity = 'WARN';
    return [
        'finding_key' => sha1($rule . '|' . $entityType . '|' . (int)$entityId),
        'rule_key'    => $rule,
        'severity'    => $severity,
        'entity_type' => $entityType,
        'entity_id'   => (int)$entityId,
        'title'       => mb_substr($title, 0, 255),
        'expected'    => mb_substr((string)$expected, 0, 255),
        'actual'      => mb_substr((string)$actual, 0, 255),
        'diff_amount' => $diff === null ? null : round((float)$diff, 4),
        'details_json' => empty($details) ? null : json_encode($details, JSON_UNESCAPED_UNICODE),
        'ref_url'     => $ref,
    ];
}

/** القاعدة 1: مطابقة المدفوع المخزَّن في الفاتورة مقابل سندات القبض + استهلاك الرصيد */
function mmcRuleReconciliation($pdo) {
    $tol = (float)mmcMonitorSetting('monitor_recon_diff_usd', 0.01);
    $out = [];
    $sql = "
        SELECT i.id, i.invoice_number, i.total_amount,
               i.paid_amount AS stored_paid,
               (SELECT COALESCE(SUM(r.amount_in_usd),0) FROM receivables r
                 WHERE r.invoice_id=i.id AND r.deleted_at IS NULL AND r.status!='CANCELLED'
                   AND r.transaction_type IN ('PAYMENT','ADVANCE')
                   AND r.id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL)
               ) AS recv_paid,
               (SELECT COALESCE(SUM(pcc.amount_usd),0) FROM patient_credit_consumptions pcc
                 WHERE pcc.invoice_id=i.id AND pcc.reversed_at IS NULL) AS credit_applied
        FROM invoices i
        WHERE i.status!='CANCELLED' AND i.deleted_at IS NULL
    ";
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $expected = min(round((float)$r['recv_paid'] + (float)$r['credit_applied'], 2), round((float)$r['total_amount'], 2));
        $stored = round((float)$r['stored_paid'], 2);
        $diff = round($stored - $expected, 2);
        if (abs($diff) > $tol) {
            $out[] = mmcMonitorFinding('recon.invoice_mismatch', abs($diff) >= 10 ? 'HIGH' : 'WARN',
                'invoice', (int)$r['id'], 'تباين تسوية فاتورة ' . $r['invoice_number'],
                number_format($expected, 2), number_format($stored, 2), $diff,
                ['total' => $r['total_amount'], 'receipts' => $r['recv_paid'], 'credit' => $r['credit_applied']],
                '../invoices/view_invoice.php?id=' . (int)$r['id']);
        }
        if ((float)$r['stored_paid'] > (float)$r['total_amount'] + $tol) {
            $out[] = mmcMonitorFinding('recon.overpaid_invoice', 'HIGH', 'invoice', (int)$r['id'],
                'فاتورة مدفوعة زيادة ' . $r['invoice_number'],
                '≤ ' . number_format((float)$r['total_amount'], 2), number_format((float)$r['stored_paid'], 2),
                round((float)$r['stored_paid'] - (float)$r['total_amount'], 2), [],
                '../invoices/view_invoice.php?id=' . (int)$r['id']);
        }
    }
    return $out;
}

/** القاعدة 2: سلامة أرصدة «تحت الحساب» */
function mmcRuleCreditBalances($pdo) {
    $tol = (float)mmcMonitorSetting('monitor_recon_diff_usd', 0.01);
    $out = [];
    $sql = "
        SELECT pc.id, pc.credit_usd, pc.remaining_usd,
               COALESCE((SELECT SUM(pcc.amount_usd) FROM patient_credit_consumptions pcc
                         WHERE pcc.patient_credit_id=pc.id AND pcc.reversed_at IS NULL),0) AS consumed
        FROM patient_credits pc
        WHERE pc.deleted_at IS NULL AND pc.status!='CONSUMED'
    ";
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $expected = round((float)$r['credit_usd'] - (float)$r['consumed'], 2);
        $actual = round((float)$r['remaining_usd'], 2);
        $diff = round($actual - $expected, 2);
        if (abs($diff) > $tol) {
            $out[] = mmcMonitorFinding('credit.balance_mismatch', 'HIGH', 'patient_credit', (int)$r['id'],
                'رصيد تحت الحساب #' . (int)$r['id'] . ' غير متوازن',
                number_format($expected, 2), number_format($actual, 2), $diff,
                ['credit' => $r['credit_usd'], 'consumed' => $r['consumed']],
                '../patients/patients.php');
        }
    }
    return $out;
}

/** القاعدة 3: سلامة سندات القبض (نوع فارغ / سند مذكور في استهلاك مَعكوس) */
function mmcRuleReceivableSanity($pdo) {
    $out = [];
    $empty = (int)$pdo->query("SELECT COUNT(*) FROM receivables WHERE (transaction_type IS NULL OR transaction_type='') AND deleted_at IS NULL")->fetchColumn();
    if ($empty > 0) {
        $out[] = mmcMonitorFinding('receivable.empty_type', 'HIGH', 'receivable', 0,
            'سندات قبض بنوع فارغ', '0', (string)$empty, $empty, [], '');
    }
    // استهلاك مُعكوس لكن سند العكس غير مسجَّل
    $sql = "SELECT pcc.id, pcc.amount_usd FROM patient_credit_consumptions pcc
            WHERE pcc.reversed_at IS NOT NULL AND pcc.reversal_receipt_id IS NULL LIMIT 200";
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = mmcMonitorFinding('receivable.reversal_unlinked', 'HIGH', 'consumption', (int)$r['id'],
            'عكس استهلاك رصيد بلا سند قيد عكسي مرتبط', 'سند عكسي', 'غير مرتبط', (float)$r['amount_usd'], [], '');
    }
    return $out;
}

/** القاعدة 4: توازن القيود المحاسبية لكل مرجع */
function mmcRuleJournalBalance($pdo) {
    $tol = (float)mmcMonitorSetting('monitor_recon_diff_usd', 0.01);
    $out = [];
    $sql = "
        SELECT reference_type, reference_id,
               SUM(CASE WHEN entry_type='DEBIT' THEN amount ELSE 0 END) debit,
               SUM(CASE WHEN entry_type='CREDIT' THEN amount ELSE 0 END) credit,
               COUNT(*) n
        FROM accounting_entries
        WHERE deleted_at IS NULL AND reference_id IS NOT NULL
        GROUP BY reference_type, reference_id
        HAVING ABS(debit-credit) > $tol
    ";
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $diff = round((float)$r['debit'] - (float)$r['credit'], 2);
        $out[] = mmcMonitorFinding('journal.unbalanced', 'CRITICAL',
            'journal:' . $r['reference_type'], (int)$r['reference_id'],
            'قيد غير متوازن [' . $r['reference_type'] . ' #' . (int)$r['reference_id'] . ']',
            number_format((float)$r['credit'], 2), number_format((float)$r['debit'], 2), $diff,
            ['entries' => (int)$r['n']], '');
    }
    return $out;
}

/** القاعدة 5: سندات صرف مُنفَّذة بلا قيد أو بلا أثر في السجل القديم */
function mmcRuleDisbursementIntegrity($pdo) {
    $out = [];
    $sql = "
        SELECT d.id, d.voucher_number, d.amount_in_base_currency, d.legacy_table, d.legacy_id,
               (SELECT COUNT(*) FROM accounting_entries ae
                 WHERE ae.reference_type='DISBURSEMENT' AND ae.reference_id=d.id AND ae.deleted_at IS NULL) AS jr
        FROM disbursements d
        WHERE d.deleted_at IS NULL AND d.status='PAID'
          AND d.reversal_of_id IS NULL
    ";
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $jr = (int)$r['jr'];
        if ($jr !== 2) {
            $out[] = mmcMonitorFinding('disbursement.journal_missing', 'CRITICAL', 'disbursement', (int)$r['id'],
                'سند الصرف ' . $r['voucher_number'] . ' بلا قيدين متوازنين',
                '2 قيود', (string)$jr . ' قيود', (float)$r['amount_in_base_currency'], [],
                '../disbursements/disbursements.php?action=view&id=' . (int)$r['id']);
        }
        if (!$r['legacy_table'] || !$r['legacy_id']) {
            $out[] = mmcMonitorFinding('disbursement.legacy_missing', 'HIGH', 'disbursement', (int)$r['id'],
                'سند الصرف ' . $r['voucher_number'] . ' بلا أثر في السجل القديم',
                'مرجع تنفيذي', 'مفقود', (float)$r['amount_in_base_currency'], [],
                '../disbursements/disbursements.php?action=view&id=' . (int)$r['id']);
        }
    }
    return $out;
}

/** القاعدة 6: اعتمادات معلّقة أو صرف كبير بلا اعتماد مدير */
function mmcRuleApprovals($pdo) {
    $out = [];
    $hours = (int)mmcMonitorSetting('monitor_pending_approval_hours', 48);
    $large = (float)mmcMonitorSetting('monitor_large_disbursement_usd', 1000);
    $sql = "
        SELECT d.id, d.voucher_number, d.amount_in_base_currency, d.created_at,
               (SELECT COUNT(*) FROM disbursement_approvals a
                 WHERE a.disbursement_id=d.id AND a.action='PENDING') pending,
               (SELECT COUNT(*) FROM disbursement_approvals a
                 WHERE a.disbursement_id=d.id AND a.level='GENERAL_MANAGER' AND a.action='APPROVED') gm
        FROM disbursements d
        WHERE d.deleted_at IS NULL AND d.status='PENDING_APPROVAL'
    ";
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $age = (time() - strtotime($r['created_at'])) / 3600;
        if ($age >= $hours) {
            $out[] = mmcMonitorFinding('approval.stale', 'WARN', 'disbursement', (int)$r['id'],
                'سند ' . $r['voucher_number'] . ' بانتظار الاعتماد ' . round($age) . ' ساعة',
                '≤ ' . $hours . ' ساعة', round($age) . ' ساعة', (float)$r['amount_in_base_currency'], [],
                '../disbursements/disbursements.php?action=view&id=' . (int)$r['id']);
        }
        if ((float)$r['amount_in_base_currency'] >= $large && (int)$r['gm'] === 0) {
            $out[] = mmcMonitorFinding('approval.large_needs_gm', 'HIGH', 'disbursement', (int)$r['id'],
                'صرف كبير ' . $r['voucher_number'] . ' بلا اعتماد المدير العام',
                '≥ ' . $large . ' + GM', 'GM غير مكتمل', (float)$r['amount_in_base_currency'], [],
                '../disbursements/disbursements.php?action=view&id=' . (int)$r['id']);
        }
    }
    return $out;
}

/** القاعدة 7: صرفيات إرثية غير مرتبطة بسند موحّد (تتبّع مرحلي، لا إنكار) */
function mmcRuleLegacyUnlinked($pdo) {
    $out = [];
    $since = date('Y-m-d', strtotime('-30 days'));
    $queries = [
        ['operating_expenses', "SELECT id, expense_number AS ref, amount_in_base_currency amt, expense_date d
            FROM operating_expenses WHERE deleted_at IS NULL AND approval_status='APPROVED'
              AND expense_date>=? AND (disbursement_id IS NULL OR disbursement_id=0) LIMIT 500", 'invoice'],
        ['payments', "SELECT id, payment_number AS ref, amount_in_base_currency amt, payment_date d
            FROM payments WHERE deleted_at IS NULL AND direction='OUTGOING' AND status='COMPLETED'
              AND payment_date>=? AND (disbursement_id IS NULL OR disbursement_id=0) LIMIT 500", 'payment'],
    ];
    foreach ($queries as [$table, $sql, $type]) {
        $st = $pdo->prepare($sql);
        $st->execute([$since]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) continue;
        $sum = 0; foreach ($rows as $r) $sum += (float)$r['amt'];
        $out[] = mmcMonitorFinding('legacy.unlinked_outflow', 'INFO', $type, 0,
            'صرفيات إرثية بلا سند موحّد (' . $table . ') خلال 30 يومًا',
            'صفر', count($rows) . ' سند', round($sum, 2),
            ['count' => count($rows), 'sample' => array_slice(array_column($rows, 'ref'), 0, 5)], '');
    }
    return $out;
}

/** القاعدة 8: مؤشرات التدفق (نسبة مستردات / هبوط صافي التدفق) */
function mmcRuleDailyKpi($pdo) {
    if (!function_exists('getFinancialSummary')) return [];
    $out = [];
    $today = getFinancialSummary($pdo, date('Y-m-d'), date('Y-m-d'));
    $yest  = getFinancialSummary($pdo, date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day')));
    $ratioWarn = (float)mmcMonitorSetting('monitor_refund_ratio_warn', 0.30);
    $dropPct = (float)mmcMonitorSetting('monitor_daily_net_drop_pct', 30);

    $collections = (float)($today['collections'] ?? 0);
    $refunds = (float)($today['refunds'] ?? 0);
    if ($collections > 0 && ($refunds / $collections) > $ratioWarn) {
        $out[] = mmcMonitorFinding('kpi.refund_ratio', 'WARN', 'kpi', 0,
            'نسبة المستردات إلى التحصيل اليوم مرتفعة',
            '≤ ' . round($ratioWarn * 100) . '%', round($refunds / $collections * 100, 1) . '%',
            round($refunds, 2), ['collections' => $collections, 'refunds' => $refunds], '');
    }
    $netToday = (float)($today['net_profit'] ?? 0);
    $netYest = (float)($yest['net_profit'] ?? 0);
    if ($netYest > 0) {
        $change = ($netToday - $netYest) / abs($netYest) * 100;
        if ($change <= -$dropPct) {
            $out[] = mmcMonitorFinding('kpi.net_drop', 'WARN', 'kpi', 0,
                'هبوط صافي التدفق اليومي مقارنة بالأمس',
                '≥ -' . $dropPct . '%', round($change, 1) . '%', round($netToday - $netYest, 2),
                ['today' => $netToday, 'yesterday' => $netYest], '');
        }
    }
    return $out;
}

/** القاعدة 9: إقفال الصندوق اليومي — أيام غير مُقفَلة + حركات متأخرة بعد الإقفال */
function mmcRuleCashClosing($pdo) {
    $out = [];

    // آخر 3 أيام كاملة التي فيها حركات ولم تُقفَل
    for ($i = 1; $i <= 3; $i++) {
        $day = date('Y-m-d', strtotime('-' . $i . ' day'));
        $tx = 0;
        foreach ([
            "SELECT COUNT(*) FROM receivables WHERE DATE(payment_date)=? AND deleted_at IS NULL",
            "SELECT COUNT(*) FROM payments WHERE DATE(payment_date)=? AND deleted_at IS NULL AND direction='OUTGOING'",
            "SELECT COUNT(*) FROM operating_expenses WHERE expense_date=? AND deleted_at IS NULL AND approval_status='APPROVED'",
        ] as $q) {
            $st = $pdo->prepare($q); $st->execute([$day]); $tx += (int)$st->fetchColumn();
        }
        if ($tx === 0) continue;
        $st = $pdo->prepare("SELECT COUNT(*) FROM cash_closings WHERE closing_date=? AND status='CLOSED' AND deleted_at IS NULL");
        $st->execute([$day]);
        if (!(int)$st->fetchColumn()) {
            $out[] = mmcMonitorFinding('cash.missing_closing', 'WARN', 'cash_closing', 0,
                'يوم ' . $day . ' فيه ' . $tx . ' حركة ولم يُقفَل صندوقه',
                'مُقفَل', 'غير مُقفَل', null, ['date' => $day, 'transactions' => $tx],
                'cash_closing.php?date=' . $day);
        }
    }

    // حركات أُنشئت بعد إقفال اليوم (تجاوز للقفل)
    $st = $pdo->query("SELECT id, closing_date, closed_at FROM cash_closings
        WHERE status='CLOSED' AND deleted_at IS NULL AND closed_at IS NOT NULL
          AND closing_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $late = 0;
        foreach ([
            "SELECT COUNT(*) FROM receivables WHERE payment_date=? AND created_at>? AND deleted_at IS NULL",
            "SELECT COUNT(*) FROM payments WHERE payment_date=? AND created_at>? AND deleted_at IS NULL",
            "SELECT COUNT(*) FROM operating_expenses WHERE expense_date=? AND created_at>? AND deleted_at IS NULL",
        ] as $q) {
            $s2 = $pdo->prepare($q); $s2->execute([$c['closing_date'], $c['closed_at']]); $late += (int)$s2->fetchColumn();
        }
        if ($late > 0) {
            $out[] = mmcMonitorFinding('cash.late_transaction', 'HIGH', 'cash_closing', (int)$c['id'],
                'حركات أُنشئت بعد إقفال يوم ' . $c['closing_date'],
                'صفر', (string)$late, null, ['date' => $c['closing_date'], 'closed_at' => $c['closed_at']],
                'cash_closing.php?date=' . $c['closing_date']);
        }
    }
    return $out;
}

/** قائمة القواعد مع تصنيفها (QUICK = الحرجة فقط) */
function mmcMonitorRules($quick = false) {
    $all = [
        'recon'        => ['mmcRuleReconciliation', false],
        'credit'       => ['mmcRuleCreditBalances', false],
        'receivable'   => ['mmcRuleReceivableSanity', false],
        'journal'      => ['mmcRuleJournalBalance', true],
        'disbursement' => ['mmcRuleDisbursementIntegrity', true],
        'approval'     => ['mmcRuleApprovals', false],
        'legacy'       => ['mmcRuleLegacyUnlinked', false],
        'kpi'          => ['mmcRuleDailyKpi', false],
        'cash'         => ['mmcRuleCashClosing', false],
    ];
    $out = [];
    foreach ($all as $key => [$fn, $criticalRule]) {
        if (!$quick || $criticalRule) $out[$key] = $fn;
    }
    return $out;
}

/** تنفيذ القواعد؛ القاعدة الفاشلة لا تُسقط بقية التشغيل */
function mmcMonitorCollect($pdo, $quick = false) {
    $findings = [];
    $executed = [];
    foreach (mmcMonitorRules($quick) as $key => $fn) {
        try {
            $findings = array_merge($findings, $fn($pdo));
            $executed[] = $key;
        } catch (Throwable $e) {
            $findings[] = mmcMonitorFinding('monitor.rule_error', 'HIGH', 'rule', 0,
                'فشل تنفيذ قاعدة المراقبة [' . $key . ']: ' . mb_substr($e->getMessage(), 0, 120),
                'تنفيذ ناجح', 'خطأ', null, ['rule' => $key]);
            $executed[] = $key; // اعتبرها منفذة حتى لا تُغلق تنبيهاتها القديمة خطأً
            error_log('FinancialMonitor rule ' . $key . ': ' . $e->getMessage());
        }
    }
    return [$findings, $executed];
}

/** حفظ نتيجة تشغيل مع ترحيل الحالات (خط الأساس، إعادة الظهور، الانتفاء) */
function mmcMonitorPersist($pdo, $findings, $runType, $triggeredBy, $executedRules = []) {
    $started = date('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO financial_monitor_runs (run_type, started_at, status, triggered_by) VALUES (?,?,'RUNNING',?)")
        ->execute([$runType, $started, $triggeredBy ?: null]);
    $runId = (int)$pdo->lastInsertId();

    $baselineAt = trim((string)mmcMonitorSetting('monitor_baseline_at', ''));
    $isFirstRun = ($baselineAt === '');

    $pdo->beginTransaction();
    try {
        $seen = [];
        $counts = ['CRITICAL' => 0, 'HIGH' => 0, 'WARN' => 0, 'INFO' => 0];
        $sel = $pdo->prepare("SELECT * FROM financial_monitor_findings WHERE finding_key=?");
        $ins = $pdo->prepare("INSERT INTO financial_monitor_findings
            (finding_key, rule_key, severity, entity_type, entity_id, title, expected, actual, diff_amount,
             details_json, ref_url, baseline, status, first_seen_at, last_seen_at, last_run_id, resolution_note)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $upd = $pdo->prepare("UPDATE financial_monitor_findings SET
            severity=?, title=?, expected=?, actual=?, diff_amount=?, details_json=?, ref_url=?,
            last_seen_at=?, last_run_id=?,
            status=CASE
                WHEN status IN ('RESOLVED') AND baseline=0 THEN 'OPEN'
                WHEN status='IGNORED' THEN 'IGNORED'
                ELSE status END,
            resolution_note=CASE
                WHEN status='RESOLVED' AND baseline=0 THEN 'عاد للظهور بعد الإغلاق'
                ELSE resolution_note END
            WHERE id=?");

        foreach ($findings as $f) {
            $seen[] = $f['finding_key'];
            $counts[$f['severity']]++;
            $sel->execute([$f['finding_key']]);
            $old = $sel->fetch(PDO::FETCH_ASSOC);
            if ($old) {
                $upd->execute([
                    $f['severity'], $f['title'], $f['expected'], $f['actual'], $f['diff_amount'],
                    $f['details_json'], $f['ref_url'], $started, $runId, (int)$old['id'],
                ]);
            } else {
                $baseline = $isFirstRun ? 1 : 0;
                $status = $isFirstRun ? 'ACK' : 'OPEN';
                $note = $isFirstRun ? 'خط أساس — ملاحظة تاريخية موثّقة عند تفعيل المراقبة' : null;
                $ins->execute([
                    $f['finding_key'], $f['rule_key'], $f['severity'], $f['entity_type'], $f['entity_id'],
                    $f['title'], $f['expected'], $f['actual'], $f['diff_amount'], $f['details_json'], $f['ref_url'],
                    $baseline, $status, $started, $started, $runId, $note,
                ]);
            }
        }

        // إغلاق تلقائي للتنبيهات التي انتفت أسبابها (فقط للقواعد التي نفّذت بنجاح)
        if ($executedRules && !$isFirstRun) {
            $likes = [];
            foreach ($executedRules as $r) { $likes[] = 'rule_key LIKE ?'; }
            $sql = "UPDATE financial_monitor_findings SET status='RESOLVED',
                    resolution_note='انتفى سبب التنبيه (لم يظهر في آخر فحص)', resolved_at=NOW()
                    WHERE status IN ('OPEN','ACK') AND baseline=0 AND last_run_id<>? AND (" . implode(' OR ', $likes) . ')';
            $st = $pdo->prepare($sql);
            $st->execute(array_merge([$runId], array_map(static function ($r) { return $r . '.%'; }, $executedRules)));
        }

        if ($isFirstRun) {
            $pdo->prepare("UPDATE system_settings SET setting_value=?, updated_at=NOW() WHERE setting_key='monitor_baseline_at'")
                ->execute([$started]);
        }

        $critical = $counts['CRITICAL'];
        $summary = [
            'total' => count($findings), 'counts' => $counts,
            'baseline' => $isFirstRun, 'rules' => $executedRules,
        ];
        $pdo->prepare("UPDATE financial_monitor_runs SET status='COMPLETED', finished_at=NOW(),
            findings_count=?, critical_count=?, summary_json=? WHERE id=?")
            ->execute([count($findings), $critical, json_encode($summary, JSON_UNESCAPED_UNICODE), $runId]);
        $pdo->commit();
        return ['run_id' => $runId, 'baseline' => $isFirstRun, 'counts' => $counts, 'total' => count($findings), 'rules' => $executedRules];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $pdo->prepare("UPDATE financial_monitor_runs SET status='FAILED', finished_at=NOW(), summary_json=? WHERE id=?")
            ->execute([json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE), $runId]);
        throw $e;
    }
}

/** تشغيل كامل: جمع + حفظ */
function mmcMonitorRun($pdo, $runType = 'FULL', $triggeredBy = 0, $quick = false) {
    [$findings, $executed] = mmcMonitorCollect($pdo, $quick);
    return mmcMonitorPersist($pdo, $findings, $runType, $triggeredBy, $executed);
}

/** استعلام النتائج للوحة */
function mmcMonitorFindings($pdo, $filters = []) {
    $where = ['1=1'];
    $params = [];
    if (!empty($filters['status'])) { $where[] = 'status=?'; $params[] = $filters['status']; }
    if (!empty($filters['severity'])) { $where[] = 'severity=?'; $params[] = $filters['severity']; }
    if (!empty($filters['rule'])) { $where[] = 'rule_key LIKE ?'; $params[] = '%' . $filters['rule'] . '%'; }
    if (isset($filters['baseline']) && $filters['baseline'] !== '') { $where[] = 'baseline=?'; $params[] = (int)$filters['baseline']; }
    $limit = max(1, min(500, (int)($filters['limit'] ?? 200)));
    $st = $pdo->prepare("SELECT * FROM financial_monitor_findings WHERE " . implode(' AND ', $where) .
        " ORDER BY FIELD(status,'OPEN','ACK','RESOLVED','IGNORED'), FIELD(severity,'CRITICAL','HIGH','WARN','INFO'), last_seen_at DESC LIMIT $limit");
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function mmcMonitorCounts($pdo) {
    $rows = $pdo->query("SELECT status, severity, COUNT(*) n FROM financial_monitor_findings WHERE baseline=0 GROUP BY status, severity")->fetchAll(PDO::FETCH_ASSOC);
    $out = ['open' => 0, 'ack' => 0, 'critical_open' => 0, 'high_open' => 0, 'resolved' => 0, 'ignored' => 0, 'baseline' => 0];
    foreach ($rows as $r) {
        $key = strtolower($r['status']);
        if (isset($out[$key])) $out[$key] += (int)$r['n'];
        if ($r['status'] === 'OPEN' && $r['severity'] === 'CRITICAL') $out['critical_open'] += (int)$r['n'];
        if ($r['status'] === 'OPEN' && $r['severity'] === 'HIGH') $out['high_open'] += (int)$r['n'];
    }
    $out['baseline'] = (int)$pdo->query("SELECT COUNT(*) FROM financial_monitor_findings WHERE baseline=1")->fetchColumn();
    return $out;
}

function mmcMonitorLastRun($pdo) {
    return $pdo->query("SELECT * FROM financial_monitor_runs ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
}

/** تغيير حالة تنبيه مع أثر تدقيقي */
function mmcMonitorSetStatus($pdo, $id, $status, $userId, $note = '') {
    if (!in_array($status, ['OPEN', 'ACK', 'RESOLVED', 'IGNORED'], true)) throw new RuntimeException('حالة غير صالحة');
    $st = $pdo->prepare("UPDATE financial_monitor_findings SET status=?, resolution_note=?,
        resolved_by=CASE WHEN ? IN ('RESOLVED','IGNORED') THEN ? ELSE resolved_by END,
        resolved_at=CASE WHEN ? IN ('RESOLVED','IGNORED') THEN NOW() ELSE resolved_at END
        WHERE id=?");
    $st->execute([$status, $note ?: null, $status, (int)$userId, $status, (int)$id]);
    if (function_exists('logAudit')) logAudit($pdo, 'MONITOR_' . $status, 'financial_monitor_findings', (int)$id, null, ['note' => $note]);
    return true;
}

/** مستلمو الموجز: الإداري + المحاسب بحسب الدور الموحّد (كما في التقرير المالي اليومي) */
function mmcMonitorRecipients($pdo) {
    $stmt = $pdo->query("
        SELECT DISTINCT e.id, e.first_name, e.last_name, e.telegram_chat_id, e.employee_type,
            (SELECT r.role_key FROM users u JOIN roles r ON r.id=u.role_id
             WHERE (u.employee_id=e.id OR u.id=e.user_id) AND u.deleted_at IS NULL AND u.is_active=1
             ORDER BY u.id DESC LIMIT 1) AS role_key
        FROM employees e
        WHERE e.telegram_chat_id IS NOT NULL AND e.telegram_chat_id!=''
          AND e.deleted_at IS NULL AND e.employment_status='ACTIVE'
          AND EXISTS (SELECT 1 FROM users u WHERE (u.employee_id=e.id OR u.id=e.user_id)
                      AND u.is_active=1 AND u.deleted_at IS NULL)
    ");
    return array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), static function ($row) {
        if (!function_exists('mmcRoleKeyGroup')) return true;
        return in_array(mmcRoleKeyGroup($row['role_key']), ['ADMIN', 'ACCOUNTANT'], true);
    }));
}

/** بناء موجز تليجرام (HTML). يُرسل فقط عند تفعيل الإعداد أو وجود حالة حرجة. */
function mmcMonitorBuildDigest($pdo, $run) {
    // العنوان يعكس التنبيهات الجارية فقط (خط الأساس لا يُعدّ تنبيهًا جديدًا)
    $open = ['CRITICAL' => 0, 'HIGH' => 0, 'WARN' => 0, 'INFO' => 0];
    foreach ($pdo->query("SELECT severity, COUNT(*) n FROM financial_monitor_findings
              WHERE baseline=0 AND status='OPEN' GROUP BY severity")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (isset($open[$r['severity']])) $open[$r['severity']] = (int)$r['n'];
    }
    $counts = $run['counts'] ?? ['CRITICAL' => 0, 'HIGH' => 0, 'WARN' => 0, 'INFO' => 0];
    $detected = (int)($counts['CRITICAL'] ?? 0) + (int)($counts['HIGH'] ?? 0)
              + (int)($counts['WARN'] ?? 0) + (int)($counts['INFO'] ?? 0);

    $lines = [];
    $lines[] = '<b>🛡️ المراقبة المالية — ' . htmlspecialchars(date('Y/m/d H:i')) . '</b>';
    $lines[] = '';
    $lines[] = 'مفتوحة — حرجة: <b>' . $open['CRITICAL'] . '</b> | عالية: <b>' . $open['HIGH'] . '</b> | متوسطة: ' . $open['WARN'] . ' | معلومات: ' . $open['INFO'];
    if ($detected > array_sum($open)) {
        $lines[] = 'إجمالي الحالات المكتشفة (شامل خط الأساس الموثّق): ' . $detected;
    }
    if (!empty($run['baseline'])) $lines[] = 'ℹ️ أول تشغيل: أُنشئ خط الأساس وصُنّفت الملاحظات الحالية كتاريخية موثّقة.';

    $top = mmcMonitorFindings($pdo, ['status' => 'OPEN', 'limit' => 12]);
    if ($top) {
        $lines[] = '';
        $lines[] = '<b>أبرز التنبيهات المفتوحة:</b>';
        foreach ($top as $f) {
            $tag = ['CRITICAL' => '🔴', 'HIGH' => '🟠', 'WARN' => '🟡', 'INFO' => '🔵'][$f['severity']] ?? '•';
            $line = $tag . ' ' . htmlspecialchars(mb_substr($f['title'], 0, 90));
            if ($f['diff_amount'] !== null && (float)$f['diff_amount'] != 0) {
                $line .= ' <i>(' . htmlspecialchars(number_format((float)$f['diff_amount'], 2)) . ')</i>';
            }
            $lines[] = $line;
        }
    } else {
        $lines[] = '';
        $lines[] = '✅ لا توجد تنبيهات مفتوحة حاليًا.';
    }
    $lines[] = '';
    $lines[] = '📄 اللوحة: /pages/financial_reports/financial_monitoring.php';
    return implode("\n", $lines);
}

/** إرسال الموجز عبر تليجرام (يعتمد على bot_functions/TelegramAPI إن وُجد) */
function mmcMonitorNotify($pdo, $run, $force = false) {
    $enabled = (bool)mmcMonitorSetting('monitor_telegram_enabled', true);
    $critical = (int)($run['counts']['CRITICAL'] ?? 0);
    if (!$enabled && !($force && $critical > 0)) return ['sent' => 0, 'skipped' => true];

    $botFile = APP_ROOT . '/pages/ai_reminder/bot_functions.php';
    if (!file_exists($botFile)) return ['sent' => 0, 'skipped' => true, 'reason' => 'bot_functions missing'];
    require_once $botFile;
    if (!function_exists('getTelegramAPI')) return ['sent' => 0, 'skipped' => true, 'reason' => 'TelegramAPI missing'];

    $text = mmcMonitorBuildDigest($pdo, $run);
    $api = getTelegramAPI();
    if (!$api->isConfigured()) return ['sent' => 0, 'skipped' => true, 'reason' => 'token missing'];

    $recipients = mmcMonitorRecipients($pdo);
    $sent = 0;
    foreach ($recipients as $emp) {
        $res = $api->sendMessage((int)$emp['telegram_chat_id'], $text, 'HTML');
        if (!empty($res['success'])) $sent++;
    }
    if ($sent > 0) {
        $pdo->prepare("UPDATE financial_monitor_runs SET notified_at=NOW() WHERE id=?")->execute([(int)$run['run_id']]);
    }
    return ['sent' => $sent, 'recipients' => count($recipients)];
}
