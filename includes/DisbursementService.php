<?php
/**
 * نظام الصرفيات الموحّد — طبقة الخدمات
 * سند صرف واحد لكل أنواع الخروج النقدي، باعتماد وقيود آلية وأثر رجعي بسند عكسي.
 * المبالغ تُخزَّن دائمًا موجبة؛ الاتجاه يحدّده النوع فقط.
 */

function mmcDisbursementTypes() {
    return [
        'OPERATING_EXPENSE' => ['label' => 'مصروف تشغيلي', 'debit' => 'مصروف تشغيلي', 'icon' => 'bi-receipt'],
        'SUPPLIER_PAYMENT'  => ['label' => 'دفع مورد', 'debit' => 'دفعات الموردين', 'icon' => 'bi-truck'],
        'PATIENT_REFUND'    => ['label' => 'استرداد مريض', 'debit' => 'مستردات المرضى', 'icon' => 'bi-arrow-return-left'],
        'INVOICE_SURPLUS'   => ['label' => 'صرف فائض فاتورة', 'debit' => 'إلغاء إيراد / صرف فائض', 'icon' => 'bi-cash-coin'],
        'SALARY_PAYMENT'    => ['label' => 'صرف راتب', 'debit' => 'رواتب وأجور', 'icon' => 'bi-people'],
    ];
}

function mmcDisbursementTypeLabel($type) {
    $types = mmcDisbursementTypes();
    return $types[$type]['label'] ?? $type;
}

function mmcDisbursementStatusLabel($status) {
    return match ($status) {
        'DRAFT'            => 'مسودة',
        'PENDING_APPROVAL' => 'بانتظار الاعتماد',
        'APPROVED'         => 'معتمد',
        'REJECTED'         => 'مرفوض',
        'PAID'             => 'مُنفَّذ',
        'REVERSED'         => 'معكوس',
        default            => $status,
    };
}

/** تحويل طرق الدفع المسطّرة إلى القيم المسموح بها في الجداول القديمة */
function mmcLegacyPaymentMethod($method) {
    $m = strtolower(trim((string)$method));
    if (str_contains($m, 'sham') || str_contains($m, 'shah')) return 'SHAM_CASH';
    if (str_contains($m, 'syriatel') || str_contains($m, 'mtn') || str_contains($m, 'wallet')) return 'MOBILE_WALLET';
    return match ($m) {
        'credit_card', 'visa', 'mastercard' => 'CREDIT_CARD',
        'bank_transfer', 'bank'            => 'BANK_TRANSFER',
        'check', 'cheque'                  => 'CHECK',
        default                            => 'CASH',
    };
}

function mmcGetDisbursement($pdo, $id) {
    $st = $pdo->prepare("SELECT * FROM disbursements WHERE id=? AND deleted_at IS NULL");
    $st->execute([(int)$id]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

function mmcGetDisbursementApprovals($pdo, $id) {
    $st = $pdo->prepare("SELECT a.*, u.full_name AS user_name FROM disbursement_approvals a
        LEFT JOIN users u ON u.id=a.user_id WHERE a.disbursement_id=? ORDER BY a.id");
    $st->execute([(int)$id]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function mmcGetDisbursementJournal($pdo, $id, $reversal = false) {
    $type = $reversal ? 'DISBURSEMENT_REVERSAL' : 'DISBURSEMENT';
    $st = $pdo->prepare("SELECT * FROM accounting_entries
        WHERE reference_type=? AND reference_id=? AND deleted_at IS NULL ORDER BY id");
    $st->execute([$type, (int)$id]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** هل المستخدم مدير/system admin (يسمح له باجتياز قاعدة فصل المهام)؟ */
function mmcIsTopAdmin($pdo, $userId) {
    $st = $pdo->prepare("SELECT r.role_key FROM users u LEFT JOIN roles r ON r.id=u.role_id WHERE u.id=?");
    $st->execute([(int)$userId]);
    $key = strtoupper((string)$st->fetchColumn());
    return (int)$userId === 1 || in_array($key, ['ADMIN', 'SUPER_ADMIN'], true);
}

/**
 * إنشاء سند صرف جديد (مسودة). لا يُنفَّذ ولا يُقيَّد قبل الاعتماد والدفع.
 */
function mmcCreateDisbursement($pdo, $data, $userId) {
    $types = mmcDisbursementTypes();
    $type = $data['voucher_type'] ?? '';
    if (!isset($types[$type])) throw new RuntimeException('نوع السند غير صالح');
    $amount = round((float)($data['amount'] ?? 0), 4);
    if ($amount <= 0) throw new RuntimeException('مبلغ الصرف يجب أن يكون أكبر من صفر');
    $rate = (float)($data['exchange_rate'] ?? 1);
    if ($rate <= 0) $rate = 1;
    $currency = strtoupper(trim((string)($data['currency'] ?? 'USD'))) ?: 'USD';
    $base = round($amount * $rate, 4);
    $date = $data['voucher_date'] ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)) $date = date('Y-m-d');
    $beneficiary = trim((string)($data['beneficiary'] ?? ''));

    $patientId = !empty($data['patient_id']) ? (int)$data['patient_id'] : null;
    $supplierId = !empty($data['supplier_id']) ? (int)$data['supplier_id'] : null;
    $employeeId = !empty($data['employee_id']) ? (int)$data['employee_id'] : null;
    $invoiceId = !empty($data['invoice_id']) ? (int)$data['invoice_id'] : null;
    $sourceId = !empty($data['source_id']) ? (int)$data['source_id'] : null;

    // إكمال تلقائي من المصدر
    if ($type === 'INVOICE_SURPLUS' && $invoiceId) {
        $st = $pdo->prepare("SELECT patient_id, invoice_number, total_amount FROM invoices WHERE id=? AND deleted_at IS NULL");
        $st->execute([$invoiceId]);
        $inv = $st->fetch(PDO::FETCH_ASSOC);
        if ($inv) {
            if (!$patientId) $patientId = (int)$inv['patient_id'];
            if (empty($data['description'])) $data['description'] = 'صرف فائض عن الفاتورة ' . $inv['invoice_number'];
        }
    }
    if ($type === 'SALARY_PAYMENT' && $sourceId) {
        $st = $pdo->prepare("SELECT employee_id, net_salary, salary_month FROM salary_payments WHERE id=? AND deleted_at IS NULL");
        $st->execute([$sourceId]);
        $sal = $st->fetch(PDO::FETCH_ASSOC);
        if ($sal) {
            if (!$employeeId) $employeeId = (int)$sal['employee_id'];
            if (empty($data['description'])) $data['description'] = 'صرف راتب شهر ' . substr($sal['salary_month'], 0, 7);
        }
    }
    if ($type === 'PATIENT_REFUND' && $sourceId) {
        $st = $pdo->prepare("SELECT patient_id, original_currency FROM patient_credits WHERE id=? AND deleted_at IS NULL");
        $st->execute([$sourceId]);
        $cr = $st->fetch(PDO::FETCH_ASSOC);
        if ($cr) {
            if (!$patientId) $patientId = (int)$cr['patient_id'];
        }
    }
    // ===== تحصين وقائي: رفض السند قبل إنشائه إذا كان مصدره غير سليم =====
    if ($type === 'PATIENT_REFUND') {
        if (($data['source_table'] ?? '') !== 'patient_credits' || !$sourceId) {
            throw new RuntimeException('استرداد المريض يتطلب رصيدًا مرتبطًا من نوع patient_credits');
        }
        $st = $pdo->prepare("SELECT remaining_usd FROM patient_credits WHERE id=? AND deleted_at IS NULL");
        $st->execute([$sourceId]);
        $remaining = (float)$st->fetchColumn();
        if ($remaining + 0.0001 < $base) {
            throw new RuntimeException('المبلغ (' . number_format($base, 2) . ') يتجاوز الرصيد المتاح (' . number_format($remaining, 2) . ')');
        }
    }
    if ($type === 'SUPPLIER_PAYMENT' && $sourceId && ($data['source_table'] ?? '') === 'supplier_invoices') {
        $st = $pdo->prepare("SELECT remaining FROM supplier_invoices WHERE id=? AND deleted_at IS NULL");
        $st->execute([$sourceId]);
        $remaining = (float)$st->fetchColumn();
        if ($remaining + 0.0001 < $base) {
            throw new RuntimeException('الدفع يتجاوز المتبقي على فاتورة المورد (' . number_format($remaining, 2) . ')');
        }
    }
    if ($type === 'SALARY_PAYMENT') {
        if (!$sourceId) throw new RuntimeException('صرف الراتب يتطلب سجل راتب مرتبط');
        $st = $pdo->prepare("SELECT net_salary, paid_amount FROM salary_payments WHERE id=? AND deleted_at IS NULL");
        $st->execute([$sourceId]);
        $sal = $st->fetch(PDO::FETCH_ASSOC);
        if (!$sal) throw new RuntimeException('سجل الراتب المرتبط غير موجود');
        $due = (float)$sal['net_salary'] - (float)$sal['paid_amount'];
        if ($due + 0.0001 < $base) {
            throw new RuntimeException('المبلغ يتجاوز المستحق (' . number_format($due, 2) . ') لهذا الراتب');
        }
    }
    if ($type === 'INVOICE_SURPLUS' && $invoiceId) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE id=? AND deleted_at IS NULL");
        $st->execute([$invoiceId]);
        if (!(int)$st->fetchColumn()) throw new RuntimeException('الفاتورة المرتبطة غير موجودة');
    }

    if (!$beneficiary) {
        $beneficiary = $patientId ? 'مريض #' . $patientId : ($supplierId ? 'مورد #' . $supplierId : ($employeeId ? 'موظف #' . $employeeId : '—'));
    }

    $number = generateInvoiceNumber($pdo, 'disbursements', 'DISB');
    $st = $pdo->prepare("
        INSERT INTO disbursements
        (voucher_number, voucher_type, source_table, source_id, patient_id, supplier_id, employee_id, invoice_id,
         expense_category_id, cost_center_id, beneficiary, amount, currency, exchange_rate, amount_in_base_currency,
         payment_method, voucher_date, due_date, description, notes, receipt_number, status,
         requested_by, created_by, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'DRAFT',?,?,NOW())
    ");
    $st->execute([
        $number, $type,
        $data['source_table'] ?? null, $sourceId,
        $patientId, $supplierId, $employeeId, $invoiceId,
        !empty($data['expense_category_id']) ? (int)$data['expense_category_id'] : null,
        !empty($data['cost_center_id']) ? (int)$data['cost_center_id'] : null,
        mb_substr($beneficiary, 0, 200), $amount, $currency, $rate, $base,
        $data['payment_method'] ?? 'CASH', $date,
        !empty($data['due_date']) ? $data['due_date'] : null,
        $data['description'] ?? null, $data['notes'] ?? null, $data['receipt_number'] ?? null,
        (int)$userId, (int)$userId,
    ]);
    $id = (int)$pdo->lastInsertId();
    if (function_exists('logAudit')) {
        logAudit($pdo, 'CREATE', 'disbursements', $id, null, ['voucher' => $number, 'type' => $type, 'amount' => $base]);
    }
    return ['success' => true, 'id' => $id, 'voucher' => $number, 'amount' => $base];
}

/** رفع السند للاعتماد: يُنشئ خطوات محاسب (إلزامي) ومدير عام إن تجاوز الحد */
function mmcSubmitDisbursement($pdo, $id, $userId) {
    $d = mmcGetDisbursement($pdo, $id);
    if (!$d) throw new RuntimeException('السند غير موجود');
    if ($d['status'] !== 'DRAFT') throw new RuntimeException('لا يمكن رفع سند غير مسودة للاعتماد');

    $threshold = (float)(getSystemSetting('expense_gm_threshold', 'financial', 1000) ?: 1000);
    $levels = ['ACCOUNTANT'];
    if ((float)$d['amount_in_base_currency'] >= $threshold) $levels[] = 'GENERAL_MANAGER';

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE disbursements SET status='PENDING_APPROVAL', updated_by=? WHERE id=?")
            ->execute([(int)$userId, (int)$id]);
        $ins = $pdo->prepare("INSERT IGNORE INTO disbursement_approvals (disbursement_id, level, action, created_at) VALUES (?, ?, 'PENDING', NOW())");
        foreach ($levels as $lv) $ins->execute([(int)$id, $lv]);
        if (function_exists('logAudit')) logAudit($pdo, 'SUBMIT', 'disbursements', (int)$id, null, ['levels' => $levels]);
        $pdo->commit();
        return ['success' => true, 'levels' => $levels];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** قرار اعتماد / رفض لمستوى واحد */
function mmcDecideDisbursement($pdo, $id, $level, $userId, $action, $note = '') {
    $d = mmcGetDisbursement($pdo, $id);
    if (!$d) throw new RuntimeException('السند غير موجود');
    if ($d['status'] !== 'PENDING_APPROVAL') throw new RuntimeException('السند ليس بانتظار الاعتماد');
    if (!in_array($action, ['APPROVED', 'REJECTED'], true)) throw new RuntimeException('القرار غير صالح');
    if (!in_array($level, ['ACCOUNTANT', 'GENERAL_MANAGER'], true)) throw new RuntimeException('مستوى الاعتماد غير صالح');
    if ((int)$d['requested_by'] === (int)$userId && !mmcIsTopAdmin($pdo, $userId)) {
        throw new RuntimeException('فصل المهام: لا يمكن لمن أنشأ السند أن يعتمده');
    }

    $pdo->beginTransaction();
    try {
        $up = $pdo->prepare("UPDATE disbursement_approvals SET action=?, user_id=?, note=?, acted_at=NOW() WHERE disbursement_id=? AND level=?");
        $up->execute([$action, (int)$userId, $note ?: null, (int)$id, $level]);
        if ($up->rowCount() === 0) throw new RuntimeException('هذا المستوى غير مطلوب لهذا السند');

        $rows = $pdo->prepare("SELECT level, action FROM disbursement_approvals WHERE disbursement_id=?");
        $rows->execute([(int)$id]);
        $all = $rows->fetchAll(PDO::FETCH_ASSOC);
        $rejected = false; $allApproved = true;
        foreach ($all as $a) {
            if ($a['action'] === 'REJECTED') $rejected = true;
            if ($a['action'] !== 'APPROVED') $allApproved = false;
        }
        $newStatus = $rejected ? 'REJECTED' : ($allApproved ? 'APPROVED' : 'PENDING_APPROVAL');
        if ($newStatus === 'APPROVED') {
            $pdo->prepare("UPDATE disbursements SET status='APPROVED', approved_by=?, approved_at=NOW(), updated_by=? WHERE id=?")
                ->execute([(int)$userId, (int)$userId, (int)$id]);
        } else {
            $pdo->prepare("UPDATE disbursements SET status=?, updated_by=? WHERE id=?")
                ->execute([$newStatus, (int)$userId, (int)$id]);
        }
        if (function_exists('logAudit')) logAudit($pdo, $action, 'disbursements', (int)$id, null, ['level' => $level, 'note' => $note]);
        $pdo->commit();
        return ['success' => true, 'status' => $newStatus];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** تسجيل القيد المحاسبي: مدين المصروف / دائن النقد (أو العكس في السند العكسي) */
function mmcPostDisbursementJournal($pdo, $d, $userId, $reversal = false, $voucherNumber = '') {
    $types = mmcDisbursementTypes();
    $type = $d['voucher_type'];
    $amount = round((float)$d['amount_in_base_currency'], 2);
    $refType = $reversal ? 'DISBURSEMENT_REVERSAL' : 'DISBURSEMENT';
    $voucher = $voucherNumber ?: $d['voucher_number'];
    $debitDesc = ($types[$type]['debit'] ?? 'مصروف') . ' — سند ' . $voucher
        . ($d['beneficiary'] ? ' / ' . $d['beneficiary'] : '');
    $creditDesc = 'النقد/البنك (' . ($d['payment_method'] ?? 'CASH') . ') — سند ' . $voucher;
    $first = $reversal ? 'CREDIT' : 'DEBIT';
    $second = $reversal ? 'DEBIT' : 'CREDIT';

    $st = $pdo->prepare("INSERT INTO accounting_entries
        (reference_type, reference_id, amount, entry_type, description, entry_date, created_by, created_at)
        VALUES (?,?,?,?,?,?,?,NOW())");
    $st->execute([$refType, (int)$d['id'], $amount, $first, $debitDesc, $d['voucher_date'], (int)$userId]);
    $st->execute([$refType, (int)$d['id'], $amount, $second, $creditDesc, $d['voucher_date'], (int)$userId]);
}

/** تحصين وقائي: رفض التنفيذ إذا كان القيد غير متوازن (داخل المعاملة → تراجع كامل) */
function mmcAssertJournalBalanced($pdo, $id, $refType) {
    $st = $pdo->prepare("SELECT entry_type, SUM(amount) total FROM accounting_entries
        WHERE reference_type=? AND reference_id=? AND deleted_at IS NULL GROUP BY entry_type");
    $st->execute([$refType, (int)$id]);
    $debit = 0.0; $credit = 0.0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['entry_type'] === 'DEBIT') $debit = (float)$r['total'];
        elseif ($r['entry_type'] === 'CREDIT') $credit = (float)$r['total'];
    }
    if (abs($debit - $credit) > 0.01) {
        throw new RuntimeException('القيد المحاسبي غير متوازن (مدين ' . number_format($debit, 2)
            . ' / دائن ' . number_format($credit, 2) . ') — أُلغي التنفيذ');
    }
    return true;
}

/** كتابة الأثر في الجدول القديم المقابل حتى تعمل التقارير الحالية دون تعديلها */
function mmcSyncDisbursementToLegacy($pdo, $d, $userId, $preGenerated = []) {
    $type = $d['voucher_type'];
    $method = mmcLegacyPaymentMethod($d['payment_method']);
    $amount = (float)$d['amount'];
    $base = (float)$d['amount_in_base_currency'];
    $rate = (float)($d['exchange_rate'] ?? 1);
    $id = (int)$d['id'];

    if ($type === 'OPERATING_EXPENSE') {
        $number = $preGenerated['expense'] ?? generateInvoiceNumber($pdo, 'operating_expenses', 'EXP');
        $st = $pdo->prepare("
            INSERT INTO operating_expenses
            (expense_number, expense_category_id, expense_date, amount, currency, amount_in_base_currency,
             description, description_ar, payment_method, receipt_number, notes, approval_status,
             approved_by, approved_at, requested_by, created_by, beneficiary, cost_center_id, department_id, disbursement_id)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,'APPROVED',?,?,?,?,?,?,?,?)
        ");
        $st->execute([
            $number, (int)($d['expense_category_id'] ?? 0) ?: null, $d['voucher_date'], $amount, $d['currency'], $base,
            $d['description'], $d['description'], $method, $d['receipt_number'], $d['notes'],
            (int)$userId, date('Y-m-d H:i:s'), (int)($d['requested_by'] ?? $userId), (int)$userId,
            $d['beneficiary'], $d['cost_center_id'], $d['cost_center_id'], $id,
        ]);
        return ['operating_expenses', (int)$pdo->lastInsertId()];
    }

    if ($type === 'SUPPLIER_PAYMENT') {
        $number = $preGenerated['payment'] ?? generateInvoiceNumber($pdo, 'payments', 'PAY');
        $st = $pdo->prepare("
            INSERT INTO payments
            (payment_number, payment_type_id, direction, source_type, source_id, destination_type,
             amount, amount_in_usd, currency, exchange_rate, amount_in_base_currency,
             supplier_invoice_id, payment_method, payment_date, receipt_number, notes,
             status, approval_status, approved_by, approved_at, beneficiary, cost_center_id, disbursement_id, created_by)
            VALUES (?,6,'OUTGOING','SUPPLIER',?,'CASH',?,?,?,?,?,?,?,?,?,?,'COMPLETED','APPROVED',?,?,?,?,?,?)
        ");
        $st->execute([
            $number, $d['supplier_id'], $amount, $amount, $d['currency'], $rate, $base,
            $d['source_table'] === 'supplier_invoices' ? $d['source_id'] : null,
            $method, $d['voucher_date'], $d['receipt_number'], $d['notes'],
            (int)$userId, date('Y-m-d H:i:s'), $d['beneficiary'], $d['cost_center_id'], $id, (int)$userId,
        ]);
        $legacyId = (int)$pdo->lastInsertId();
        $siId = $d['source_table'] === 'supplier_invoices' ? (int)$d['source_id'] : 0;
        if ($siId) {
            $pdo->prepare("UPDATE supplier_invoices SET paid_amount=paid_amount+?, remaining=GREATEST(0,remaining-?),
                status=CASE WHEN remaining-?<=0.001 THEN 'PAID' ELSE 'PARTIAL' END, updated_at=NOW(), updated_by=? WHERE id=?")
                ->execute([$amount, $amount, $amount, $userId, $siId]);
        }
        if ($d['supplier_id']) {
            $pdo->prepare("UPDATE suppliers SET current_balance=GREATEST(0,current_balance-?), updated_at=NOW(), updated_by=? WHERE id=?")
                ->execute([$base, $userId, (int)$d['supplier_id']]);
        }
        return ['payments', $legacyId];
    }

    if (in_array($type, ['PATIENT_REFUND', 'INVOICE_SURPLUS'], true)) {
        $isRefund = $type === 'PATIENT_REFUND';
        $prefix = $isRefund ? 'REF' : 'EXC';
        $number = $preGenerated['receivable'] ?? generateInvoiceNumber($pdo, 'receivables', $prefix);
        $st = $pdo->prepare("
            INSERT INTO receivables
            (receipt_number, batch_id, patient_id, invoice_id, amount_paid, paid_currency, exchange_rate,
             amount_in_usd, transaction_type, payment_method, method_id, payment_date, notes, status,
             created_by, disbursement_id, target_currency)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'COMPLETED',?,?,?)
        ");
        $st->execute([
            $number, generateBatchId(), (int)($d['patient_id'] ?? 0), $d['invoice_id'],
            $amount, $d['currency'], $rate, $base,
            $isRefund ? 'REFUND' : 'EXCHANGE_OUT', $method, null, $d['voucher_date'],
            ($d['notes'] ? $d['notes'] . ' — ' : '') . 'سند صرف ' . $d['voucher_number'],
            (int)$userId, $id, $isRefund ? null : $d['currency'],
        ]);
        $legacyId = (int)$pdo->lastInsertId();

        if ($isRefund && $d['source_table'] === 'patient_credits' && $d['source_id']) {
            $pdo->prepare("INSERT INTO patient_credit_consumptions
                (patient_credit_id, patient_id, invoice_id, receivable_id, amount_usd, created_by, created_at)
                VALUES (?,?,NULL,?,?,?,NOW())")
                ->execute([(int)$d['source_id'], (int)($d['patient_id'] ?? 0), $legacyId, $amount, $userId]);
            $pdo->prepare("UPDATE patient_credits SET remaining_usd=GREATEST(0,remaining_usd-?),
                status=CASE WHEN remaining_usd-?<=0.001 THEN 'CONSUMED' ELSE 'PARTIAL' END,
                updated_at=NOW(), updated_by=? WHERE id=?")
                ->execute([$amount, $amount, $userId, (int)$d['source_id']]);
        }
        return ['receivables', $legacyId];
    }

    if ($type === 'SALARY_PAYMENT') {
        if (!$d['source_id']) throw new RuntimeException('صرف الراتب يحتاج سجل راتب مرتبط');
        // قيد نقدي في سجل المدفوعات حتى يُحتسب ضمن المصروفات في كل التقارير
        $payNumber = $preGenerated['payment'] ?? generateInvoiceNumber($pdo, 'payments', 'PAY');
        $pdo->prepare("
            INSERT INTO payments
            (payment_number, payment_type_id, direction, source_type, source_id, destination_type,
             amount, amount_in_usd, currency, exchange_rate, amount_in_base_currency,
             payment_method, payment_date, receipt_number, notes, status, approval_status,
             approved_by, approved_at, beneficiary, disbursement_id, created_by)
            VALUES (?,6,'OUTGOING','EMPLOYEE',?,'CASH',?,?,?,?,?,?,?,?,?,'COMPLETED','APPROVED',?,?,?,?,?)
        ")->execute([
            $payNumber, (int)($d['employee_id'] ?? 0) ?: null, $base, $base, $d['currency'], $rate, $base,
            in_array($method, ['CASH', 'BANK_TRANSFER', 'CHECK'], true) ? $method : 'CASH',
            $d['voucher_date'], $d['receipt_number'], $d['notes'],
            (int)$userId, date('Y-m-d H:i:s'), $d['beneficiary'], $id, (int)$userId,
        ]);
        $paymentId = (int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE salary_payments SET paid_amount=paid_amount+?, payment_date=?, payment_method=?,
            bank_reference=?, status=CASE WHEN paid_amount+?>=net_salary-0.01 THEN 'PAID' ELSE 'PARTIAL' END,
            approved_by=?, approved_at=?, updated_at=NOW(), updated_by=?, disbursement_id=? WHERE id=?")
            ->execute([
                (float)$d['amount_in_base_currency'], $d['voucher_date'],
                in_array($method, ['CASH', 'BANK_TRANSFER', 'CHECK'], true) ? $method : 'CASH',
                $d['receipt_number'], (float)$d['amount_in_base_currency'],
                (int)$userId, date('Y-m-d H:i:s'), (int)$userId, $id, (int)$d['source_id'],
            ]);
        return ['payments', $paymentId];
    }

    throw new RuntimeException('نوع سند غير مدعوم في المزامنة');
}

/** تنفيذ السند: قيد + أثر في النظام القديم + تدقيق */
function mmcPayDisbursement($pdo, $id, $userId) {
    $d = mmcGetDisbursement($pdo, $id);
    if (!$d) throw new RuntimeException('السند غير موجود');
    if ($d['status'] !== 'APPROVED') throw new RuntimeException('يجب اعتماد السند قبل تنفيذه');
    if ($d['legacy_id']) throw new RuntimeException('السند مُنفَّذ مسبقًا');

    // توليد الأرقام قبل المعاملة (ينفّذ DDL على جدول التسلسل)
    $pre = [];
    if ($d['voucher_type'] === 'OPERATING_EXPENSE') $pre['expense'] = generateInvoiceNumber($pdo, 'operating_expenses', 'EXP');
    if ($d['voucher_type'] === 'SUPPLIER_PAYMENT')  $pre['payment'] = generateInvoiceNumber($pdo, 'payments', 'PAY');
    if (in_array($d['voucher_type'], ['PATIENT_REFUND', 'INVOICE_SURPLUS'], true)) {
        $pre['receivable'] = generateInvoiceNumber($pdo, 'receivables', $d['voucher_type'] === 'PATIENT_REFUND' ? 'REF' : 'EXC');
    }

    $pdo->beginTransaction();
    try {
        [$legacyTable, $legacyId] = mmcSyncDisbursementToLegacy($pdo, $d, $userId, $pre);
        $pdo->prepare("UPDATE disbursements SET status='PAID', paid_by=?, paid_at=NOW(), legacy_table=?, legacy_id=?, updated_by=? WHERE id=?")
            ->execute([(int)$userId, $legacyTable, $legacyId, (int)$userId, (int)$id]);
        $fresh = mmcGetDisbursement($pdo, $id);
        mmcPostDisbursementJournal($pdo, $fresh, $userId, false);
        mmcAssertJournalBalanced($pdo, (int)$id, 'DISBURSEMENT');
        if (function_exists('logAudit')) logAudit($pdo, 'PAY', 'disbursements', (int)$id, null, ['voucher' => $d['voucher_number'], 'legacy' => "$legacyTable#$legacyId"]);
        $pdo->commit();
        return ['success' => true, 'legacy_table' => $legacyTable, 'legacy_id' => $legacyId];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** فك أثر السند في الجداول القديمة عند العكس */
function mmcReverseLegacyEffect($pdo, $d, $userId) {
    $table = $d['legacy_table'];
    $id = (int)$d['legacy_id'];
    if (!in_array($table, ['operating_expenses', 'payments', 'receivables', 'salary_payments'], true) || !$id) return;
    $amount = round((float)$d['amount_in_base_currency'], 4);

    if ($table === 'receivables' && $d['voucher_type'] === 'PATIENT_REFUND') {
        $pdo->prepare("UPDATE patient_credit_consumptions SET reversed_at=NOW(), reversed_by=?
            WHERE receivable_id=? AND reversed_at IS NULL")->execute([(int)$userId, $id]);
        if ($d['source_table'] === 'patient_credits' && $d['source_id']) {
            $pdo->prepare("UPDATE patient_credits SET remaining_usd=remaining_usd+?, status='ACTIVE',
                updated_at=NOW(), updated_by=? WHERE id=?")
                ->execute([(float)$d['amount'], (int)$userId, (int)$d['source_id']]);
        }
        $pdo->prepare("UPDATE receivables SET deleted_at=NOW(), deleted_by=? WHERE id=?")->execute([(int)$userId, $id]);
        return;
    }
    if ($table === 'salary_payments') {
        $pdo->prepare("UPDATE salary_payments SET paid_amount=GREATEST(0,paid_amount-?),
            status=CASE WHEN paid_amount-?<=0.001 THEN 'PENDING' ELSE 'PARTIAL' END,
            updated_at=NOW(), updated_by=?, disbursement_id=NULL WHERE id=?")
            ->execute([$amount, $amount, (int)$userId, $id]);
        return;
    }
    if ($table === 'payments' && $d['voucher_type'] === 'SUPPLIER_PAYMENT') {
        $siId = $d['source_table'] === 'supplier_invoices' ? (int)$d['source_id'] : 0;
        if ($siId) {
            $pdo->prepare("UPDATE supplier_invoices SET paid_amount=GREATEST(0,paid_amount-?), remaining=remaining+?,
                status=CASE WHEN remaining>=total-0.001 THEN 'ISSUED' ELSE 'PARTIAL' END, updated_at=NOW(), updated_by=? WHERE id=?")
                ->execute([$amount, $amount, (int)$userId, $siId]);
        }
        if ($d['supplier_id']) {
            $pdo->prepare("UPDATE suppliers SET current_balance=current_balance+?, updated_at=NOW(), updated_by=? WHERE id=?")
                ->execute([$amount, (int)$userId, (int)$d['supplier_id']]);
        }
        $pdo->prepare("UPDATE payments SET deleted_at=NOW(), deleted_by=? WHERE id=?")->execute([(int)$userId, $id]);
        return;
    }
    if ($table === 'payments' && $d['voucher_type'] === 'SALARY_PAYMENT' && $d['source_id']) {
        $pdo->prepare("UPDATE salary_payments SET paid_amount=GREATEST(0,paid_amount-?),
            status=CASE WHEN paid_amount-?<=0.001 THEN 'PENDING' ELSE 'PARTIAL' END,
            updated_at=NOW(), updated_by=?, disbursement_id=NULL WHERE id=?")
            ->execute([$amount, $amount, (int)$userId, (int)$d['source_id']]);
        $pdo->prepare("UPDATE payments SET deleted_at=NOW(), deleted_by=? WHERE id=?")->execute([(int)$userId, $id]);
        return;
    }
    $pdo->prepare("UPDATE $table SET deleted_at=NOW(), deleted_by=? WHERE id=?")->execute([(int)$userId, $id]);
}

/** عكس سند منفَّذ بسند قيد عكسي — لا حذف ولا تعديل للسند الأصلي */
function mmcReverseDisbursement($pdo, $id, $userId, $reason = '') {
    $d = mmcGetDisbursement($pdo, $id);
    if (!$d) throw new RuntimeException('السند غير موجود');
    if ($d['status'] !== 'PAID') throw new RuntimeException('لا يمكن عكس سند غير مُنفَّذ');
    if ($d['reversing_voucher_id']) throw new RuntimeException('السند معكوس مسبقًا');

    $number = generateInvoiceNumber($pdo, 'disbursements', 'DISB');
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("
            INSERT INTO disbursements
            (voucher_number, voucher_type, source_table, source_id, patient_id, supplier_id, employee_id, invoice_id,
             expense_category_id, cost_center_id, beneficiary, amount, currency, exchange_rate, amount_in_base_currency,
             payment_method, voucher_date, description, notes, receipt_number, status,
             requested_by, paid_by, paid_at, reversal_of_id, legacy_table, legacy_id, created_by, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'PAID',?,?,NOW(),?,?,?,?,NOW())
        ");
        $st->execute([
            $number, $d['voucher_type'], $d['source_table'], $d['source_id'], $d['patient_id'], $d['supplier_id'],
            $d['employee_id'], $d['invoice_id'], $d['expense_category_id'], $d['cost_center_id'], $d['beneficiary'],
            $d['amount'], $d['currency'], $d['exchange_rate'], $d['amount_in_base_currency'], $d['payment_method'],
            date('Y-m-d'), 'عكس سند ' . $d['voucher_number'],
            ($reason ?: 'عكس سند صرف') . ' — السند الأصلي ' . $d['voucher_number'],
            $d['receipt_number'], (int)$userId, (int)$userId, (int)$id, $d['legacy_table'], $d['legacy_id'], (int)$userId,
        ]);
        $revId = (int)$pdo->lastInsertId();

        $fresh = mmcGetDisbursement($pdo, $revId);
        mmcPostDisbursementJournal($pdo, $fresh, $userId, true, $d['voucher_number']);
        mmcAssertJournalBalanced($pdo, $revId, 'DISBURSEMENT_REVERSAL');
        mmcReverseLegacyEffect($pdo, $d, $userId);

        $pdo->prepare("UPDATE disbursements SET status='REVERSED', reversed_by=?, reversed_at=NOW(),
            reversing_voucher_id=?, updated_by=? WHERE id=?")
            ->execute([(int)$userId, $revId, (int)$userId, (int)$id]);
        if (function_exists('logAudit')) logAudit($pdo, 'REVERSE', 'disbursements', (int)$id, null,
            ['reversal_voucher' => $number, 'reason' => $reason]);
        $pdo->commit();
        return ['success' => true, 'reversal_id' => $revId, 'reversal_voucher' => $number];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** ملخص الصرفيات المُقفَلة (للتقارير) */
function mmcDisbursementSummary($pdo, $from, $to) {
    $st = $pdo->prepare("SELECT voucher_type, COUNT(*) n,
        ROUND(SUM(amount_in_base_currency),2) total
        FROM disbursements
        WHERE deleted_at IS NULL AND status='PAID' AND voucher_date BETWEEN ? AND ?
        GROUP BY voucher_type ORDER BY voucher_type");
    $st->execute([$from, $to]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['voucher_type']] = ['count' => (int)$r['n'], 'total' => (float)$r['total']];
    }
    return $out;
}
