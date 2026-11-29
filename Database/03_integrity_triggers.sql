-- ============================================================
-- سلامة مالية: منع احتساب السند مرتين في التقارير
-- عند إنشاء حركة دفع مرتبطة بسند قبض، يُحدَّث السند برقم الحركة
-- فيُستبعد من مجموع المقبوضات في getFinancialSummary.
-- ============================================================

DROP TRIGGER IF EXISTS trg_payments_link_receivable;
CREATE TRIGGER trg_payments_link_receivable
AFTER INSERT ON payments
FOR EACH ROW
UPDATE receivables SET payment_id = NEW.id WHERE id = NEW.receivable_id;

DROP TRIGGER IF EXISTS trg_payments_relink_receivable;
CREATE TRIGGER trg_payments_relink_receivable
AFTER UPDATE ON payments
FOR EACH ROW
UPDATE receivables SET payment_id = NEW.id
WHERE id = NEW.receivable_id AND (payment_id IS NULL OR payment_id <> NEW.id);
