-- ---------------------------------------------------------------------------
-- Demo transaction data — 200 payment_transactions rows, Jan 2026 to 2026-07-27
-- Date: 2026-07-27
--
-- Populates student_class_payments (invoices) + payment_transactions (the
-- payments themselves) + student_deposits, for the 7 existing students in
-- this local dev database. Every FK (student_id, package_id, level_id,
-- fee_catalog_id) points at real rows already in the database.
--
-- NOT idempotent — this is one-shot demo/test data, not a schema migration.
-- Re-running it will insert a second batch of 200 rows. Local/dev use only.
-- ---------------------------------------------------------------------------

START TRANSACTION;

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, NULL, NULL, NULL, 'Registration', 1, '2026-01-01', '2026-01-31', 'ONE_TIME', 30.00, 30.00, 'PAID', NULL, NULL, '2026-01-02 10:01:00', '2026-01-02 10:01:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-02', 30.00, 'ONLINE_TRANSFER', 'FPX37937927', NULL, '2026-01-02 10:21:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, NULL, NULL, NULL, 'Deposit (refundable)', 2, '2026-01-01', '2026-01-31', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-01-02 10:57:00', '2026-01-02 10:57:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-02', 200.00, 'BANK_TRANSFER', 'TXN139782265', NULL, '2026-01-02 10:04:00');
INSERT INTO student_deposits (student_id, student_class_payment_id, amount, status, collected_at, note, created_by, created_at, updated_at) VALUES (4, @scp_id, 200.00, 'HELD', '2026-01-02', '', 10, '2026-01-02 12:00:00', '2026-01-02 12:00:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, NULL, NULL, NULL, 'Materials - Great Wall Chinese', 3, '2026-01-01', '2026-01-31', 'ONE_TIME', 124.00, 124.00, 'PAID', NULL, NULL, '2026-01-02 10:10:00', '2026-01-02 10:10:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-02', 124.00, 'CASH', 'RCPT-20260102-003', NULL, '2026-01-02 12:41:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, NULL, NULL, NULL, 'Registration', 1, '2026-01-01', '2026-01-31', 'ONE_TIME', 30.00, 30.00, 'PAID', NULL, NULL, '2026-01-03 10:58:00', '2026-01-03 10:58:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-03', 30.00, 'BANK_TRANSFER', 'TXN249938847', NULL, '2026-01-03 15:24:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, NULL, NULL, NULL, 'Deposit (refundable)', 2, '2026-01-01', '2026-01-31', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-01-03 10:01:00', '2026-01-03 10:01:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-03', 200.00, 'BANK_TRANSFER', 'TXN596977958', NULL, '2026-01-03 13:30:00');
INSERT INTO student_deposits (student_id, student_class_payment_id, amount, status, collected_at, note, created_by, created_at, updated_at) VALUES (5, @scp_id, 200.00, 'HELD', '2026-01-03', '', 10, '2026-01-03 12:00:00', '2026-01-03 12:00:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, NULL, NULL, NULL, 'Materials - Odonata', 4, '2026-01-01', '2026-01-31', 'ONE_TIME', 70.00, 70.00, 'PAID', NULL, NULL, '2026-01-03 10:53:00', '2026-01-03 10:53:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-03', 70.00, 'ONLINE_TRANSFER', 'FPX50269444', NULL, '2026-01-03 17:51:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, NULL, NULL, NULL, 'Registration', 1, '2026-01-01', '2026-01-31', 'ONE_TIME', 30.00, 30.00, 'PAID', NULL, NULL, '2026-01-08 10:01:00', '2026-01-08 10:01:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-08', 30.00, 'BANK_TRANSFER', 'TXN754515464', NULL, '2026-01-08 18:54:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, NULL, NULL, NULL, 'Deposit (refundable)', 2, '2026-01-01', '2026-01-31', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-01-08 10:27:00', '2026-01-08 10:27:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-08', 200.00, 'BANK_TRANSFER', 'TXN599524996', NULL, '2026-01-08 18:38:00');
INSERT INTO student_deposits (student_id, student_class_payment_id, amount, status, collected_at, note, created_by, created_at, updated_at) VALUES (6, @scp_id, 200.00, 'HELD', '2026-01-08', '', 10, '2026-01-08 12:00:00', '2026-01-08 12:00:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, NULL, NULL, NULL, 'Materials - Odonata', 4, '2026-01-01', '2026-01-31', 'ONE_TIME', 70.00, 70.00, 'PAID', NULL, NULL, '2026-01-08 10:33:00', '2026-01-08 10:33:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-08', 70.00, 'E_WALLET', 'EWAL82305223', NULL, '2026-01-08 12:48:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, NULL, NULL, NULL, 'Registration', 1, '2026-01-01', '2026-01-31', 'ONE_TIME', 30.00, 30.00, 'PAID', NULL, NULL, '2026-01-05 10:24:00', '2026-01-05 10:24:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-05', 30.00, 'CARD', 'AUTH335134', NULL, '2026-01-05 13:18:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, NULL, NULL, NULL, 'Deposit (refundable)', 2, '2026-01-01', '2026-01-31', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-01-05 10:19:00', '2026-01-05 10:19:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-05', 200.00, 'ONLINE_TRANSFER', 'FPX88043036', NULL, '2026-01-05 14:00:00');
INSERT INTO student_deposits (student_id, student_class_payment_id, amount, status, collected_at, note, created_by, created_at, updated_at) VALUES (7, @scp_id, 200.00, 'HELD', '2026-01-05', '', 10, '2026-01-05 12:00:00', '2026-01-05 12:00:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, NULL, NULL, NULL, 'Materials - Odonata', 4, '2026-01-01', '2026-01-31', 'ONE_TIME', 70.00, 70.00, 'PAID', NULL, NULL, '2026-01-05 10:19:00', '2026-01-05 10:19:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-05', 70.00, 'ONLINE_TRANSFER', 'FPX98161305', NULL, '2026-01-05 13:10:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, NULL, NULL, NULL, 'Registration', 1, '2026-01-01', '2026-01-31', 'ONE_TIME', 30.00, 30.00, 'PAID', NULL, NULL, '2026-01-03 10:17:00', '2026-01-03 10:17:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-03', 30.00, 'ONLINE_TRANSFER', 'FPX55515968', NULL, '2026-01-03 14:33:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, NULL, NULL, NULL, 'Deposit (refundable)', 2, '2026-01-01', '2026-01-31', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-01-03 10:48:00', '2026-01-03 10:48:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-03', 200.00, 'BANK_TRANSFER', 'TXN954356943', NULL, '2026-01-03 15:11:00');
INSERT INTO student_deposits (student_id, student_class_payment_id, amount, status, collected_at, note, created_by, created_at, updated_at) VALUES (8, @scp_id, 200.00, 'HELD', '2026-01-03', '', 10, '2026-01-03 12:00:00', '2026-01-03 12:00:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, NULL, NULL, NULL, 'Materials - Great Wall Chinese', 3, '2026-01-01', '2026-01-31', 'ONE_TIME', 124.00, 124.00, 'PAID', NULL, NULL, '2026-01-03 10:20:00', '2026-01-03 10:20:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-03', 124.00, 'CARD', 'AUTH765914', NULL, '2026-01-03 16:53:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, NULL, NULL, NULL, 'Registration', 1, '2026-01-01', '2026-01-31', 'ONE_TIME', 30.00, 30.00, 'PAID', NULL, NULL, '2026-01-04 10:19:00', '2026-01-04 10:19:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-04', 30.00, 'CARD', 'AUTH415236', NULL, '2026-01-04 14:02:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, NULL, NULL, NULL, 'Deposit (refundable)', 2, '2026-01-01', '2026-01-31', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-01-04 10:21:00', '2026-01-04 10:21:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-04', 200.00, 'BANK_TRANSFER', 'TXN430706609', NULL, '2026-01-04 17:46:00');
INSERT INTO student_deposits (student_id, student_class_payment_id, amount, status, collected_at, note, created_by, created_at, updated_at) VALUES (9, @scp_id, 200.00, 'HELD', '2026-01-04', '', 10, '2026-01-04 12:00:00', '2026-01-04 12:00:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, NULL, NULL, NULL, 'Materials - Great Wall Chinese', 3, '2026-01-01', '2026-01-31', 'ONE_TIME', 124.00, 124.00, 'PAID', NULL, NULL, '2026-01-04 10:14:00', '2026-01-04 10:14:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-04', 124.00, 'ONLINE_TRANSFER', 'FPX29258683', NULL, '2026-01-04 11:36:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'Registration', 1, '2026-01-01', '2026-01-31', 'ONE_TIME', 30.00, 30.00, 'PAID', NULL, NULL, '2026-01-10 10:02:00', '2026-01-10 10:02:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-10', 30.00, 'BANK_TRANSFER', 'TXN176808873', NULL, '2026-01-10 11:12:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'Deposit (refundable)', 2, '2026-01-01', '2026-01-31', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-01-10 10:53:00', '2026-01-10 10:53:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-10', 200.00, 'BANK_TRANSFER', 'TXN574642350', NULL, '2026-01-10 18:51:00');
INSERT INTO student_deposits (student_id, student_class_payment_id, amount, status, collected_at, note, created_by, created_at, updated_at) VALUES (10, @scp_id, 200.00, 'HELD', '2026-01-10', '', 10, '2026-01-10 12:00:00', '2026-01-10 12:00:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'Materials - Great Wall Chinese', 3, '2026-01-01', '2026-01-31', 'ONE_TIME', 124.00, 124.00, 'PAID', NULL, NULL, '2026-01-10 10:19:00', '2026-01-10 10:19:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-10', 124.00, 'BANK_TRANSFER', 'TXN296895335', NULL, '2026-01-10 18:08:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 9, NULL, 2, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-01-18 10:07:00', '2026-01-18 10:07:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-18', 201.60, 'BANK_TRANSFER', 'TXN599431260', NULL, '2026-01-18 09:38:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-18', 158.40, 'BANK_TRANSFER', 'TXN480329111', NULL, '2026-01-18 13:04:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 3, NULL, 1, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-06-03 10:33:00', '2026-06-03 10:33:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-03', 105.60, 'BANK_TRANSFER', 'TXN110914247', NULL, '2026-06-03 17:11:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-06', 214.40, 'E_WALLET', 'EWAL70079723', NULL, '2026-06-06 09:57:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 13, NULL, 3, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-07-07 10:02:00', '2026-07-07 10:02:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-07', 220.00, 'BANK_TRANSFER', 'TXN589328284', NULL, '2026-07-07 16:39:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 9, NULL, 2, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-07-08 10:48:00', '2026-07-08 10:48:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-08', 360.00, 'BANK_TRANSFER', 'TXN348247057', NULL, '2026-07-08 14:36:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 3, NULL, 1, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-02-04 10:43:00', '2026-02-04 10:43:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-04', 99.20, 'BANK_TRANSFER', 'TXN414194217', NULL, '2026-02-04 16:11:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-09', 220.80, 'ONLINE_TRANSFER', 'FPX42535255', NULL, '2026-02-09 18:16:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 3, NULL, 1, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-03-11 10:40:00', '2026-03-11 10:40:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-11', 115.20, 'CASH', 'RCPT-20260311-030', NULL, '2026-03-11 15:57:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-14', 204.80, 'BANK_TRANSFER', 'TXN239422090', NULL, '2026-03-14 17:41:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 21, NULL, 4, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-03-21 10:52:00', '2026-03-21 10:52:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-21', 320.00, 'BANK_TRANSFER', 'TXN985459498', NULL, '2026-03-21 17:14:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 13, NULL, 3, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-02-07 10:24:00', '2026-02-07 10:24:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-07', 220.00, 'ONLINE_TRANSFER', 'FPX31118830', NULL, '2026-02-07 18:36:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, 29, NULL, 5, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-06-04 10:27:00', '2026-06-04 10:27:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-04', 225.00, 'CASH', 'RCPT-20260604-034', NULL, '2026-06-04 12:21:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-14', 225.00, 'BANK_TRANSFER', 'TXN453345203', NULL, '2026-06-14 10:59:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 9, NULL, 2, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-05-26 10:06:00', '2026-05-26 10:06:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-26', 360.00, 'BANK_TRANSFER', 'TXN984406566', NULL, '2026-05-26 16:53:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, 27, NULL, 5, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-07-16 10:22:00', '2026-07-16 10:22:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-16', 360.00, 'E_WALLET', 'EWAL64232814', NULL, '2026-07-16 09:37:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 11, NULL, 2, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-07-07 10:19:00', '2026-07-07 10:19:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-07', 450.00, 'ONLINE_TRANSFER', 'FPX81216982', NULL, '2026-07-07 10:26:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 35, NULL, 6, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 500.00, 500.00, 'PAID', NULL, NULL, '2026-06-17 10:08:00', '2026-06-17 10:08:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-17', 500.00, 'CASH', 'RCPT-20260617-039', NULL, '2026-06-17 09:08:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, 25, NULL, 5, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 200.00, 200.00, 'PAID', NULL, NULL, '2026-04-06 10:06:00', '2026-04-06 10:06:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-06', 200.00, 'CASH', 'RCPT-20260406-040', NULL, '2026-04-06 10:34:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 3, NULL, 1, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-01-11 10:14:00', '2026-01-11 10:14:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-11', 320.00, 'BANK_TRANSFER', 'TXN519276171', NULL, '2026-01-11 13:30:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 3, NULL, 1, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-05-08 10:33:00', '2026-05-08 10:33:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-08', 160.00, 'BANK_TRANSFER', 'TXN216478934', NULL, '2026-05-08 15:42:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-09', 160.00, 'CASH', 'RCPT-20260509-043', NULL, '2026-05-09 11:04:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 11, NULL, 2, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-05-23 10:53:00', '2026-05-23 10:53:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-23', 450.00, 'BANK_TRANSFER', 'TXN669122488', NULL, '2026-05-23 10:16:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 9, NULL, 2, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-02-24 10:48:00', '2026-02-24 10:48:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-24', 360.00, 'ONLINE_TRANSFER', 'FPX92918676', NULL, '2026-02-24 10:07:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 13, NULL, 3, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-05-08 10:31:00', '2026-05-08 10:31:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-08', 220.00, 'CASH', 'RCPT-20260508-046', NULL, '2026-05-08 15:41:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 21, NULL, 4, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-01-12 10:07:00', '2026-01-12 10:07:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-12', 320.00, 'BANK_TRANSFER', 'TXN709176266', NULL, '2026-01-12 13:49:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 5, NULL, 1, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-04-02 10:46:00', '2026-04-02 10:46:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-02', 228.00, 'ONLINE_TRANSFER', 'FPX79117840', NULL, '2026-04-02 09:30:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-21', 172.00, 'CARD', 'AUTH385442', NULL, '2026-04-21 11:08:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 9, NULL, 2, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-06-11 10:46:00', '2026-06-11 10:46:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-11', 158.40, 'BANK_TRANSFER', 'TXN919700059', NULL, '2026-06-11 13:22:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-25', 201.60, 'CARD', 'AUTH218454', NULL, '2026-06-25 17:39:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 9, NULL, 2, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-01-14 10:40:00', '2026-01-14 10:40:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-14', 122.40, 'CASH', 'RCPT-20260114-052', NULL, '2026-01-14 13:43:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-21', 237.60, 'BANK_TRANSFER', 'TXN261857625', NULL, '2026-01-21 12:30:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 31, NULL, 6, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-02-15 10:23:00', '2026-02-15 10:23:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-15', 129.80, 'BANK_TRANSFER', 'TXN119635638', NULL, '2026-02-15 14:19:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-17', 90.20, 'BANK_TRANSFER', 'TXN799857564', NULL, '2026-02-17 13:47:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 9, NULL, 2, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-03-12 10:06:00', '2026-03-12 10:06:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-12', 118.80, 'BANK_TRANSFER', 'TXN259693542', NULL, '2026-03-12 17:18:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-29', 241.20, 'BANK_TRANSFER', 'TXN448736548', NULL, '2026-03-29 15:34:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 13, NULL, 3, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-03-12 10:45:00', '2026-03-12 10:45:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-12', 112.20, 'BANK_TRANSFER', 'TXN771241600', NULL, '2026-03-12 14:24:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-14', 107.80, 'E_WALLET', 'EWAL26472521', NULL, '2026-03-14 09:54:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 3, NULL, 1, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-07-27 10:53:00', '2026-07-27 10:53:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-27', 320.00, 'OTHER', NULL, NULL, '2026-07-27 09:53:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 13, NULL, 3, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-01-14 10:15:00', '2026-01-14 10:15:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-14', 83.60, 'BANK_TRANSFER', 'TXN270956814', NULL, '2026-01-14 15:49:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-27', 136.40, 'ONLINE_TRANSFER', 'FPX73439043', NULL, '2026-01-27 13:29:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 21, NULL, 4, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-02-21 10:41:00', '2026-02-21 10:41:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-21', 320.00, 'ONLINE_TRANSFER', 'FPX11657463', NULL, '2026-02-21 14:38:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 35, NULL, 6, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 500.00, 500.00, 'PAID', NULL, NULL, '2026-03-14 10:07:00', '2026-03-14 10:07:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-14', 500.00, 'ONLINE_TRANSFER', 'FPX52821679', NULL, '2026-03-14 14:25:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, 25, NULL, 5, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 200.00, 200.00, 'PAID', NULL, NULL, '2026-03-21 10:44:00', '2026-03-21 10:44:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-21', 200.00, 'ONLINE_TRANSFER', 'FPX68921433', NULL, '2026-03-21 18:06:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 21, NULL, 4, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-04-18 10:27:00', '2026-04-18 10:27:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-18', 320.00, 'CASH', 'RCPT-20260418-066', NULL, '2026-04-18 10:43:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 13, NULL, 3, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-06-06 10:12:00', '2026-06-06 10:12:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-06', 103.40, 'BANK_TRANSFER', 'TXN306530592', NULL, '2026-06-06 10:32:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-20', 116.60, 'BANK_TRANSFER', 'TXN783957012', NULL, '2026-06-20 10:19:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 35, NULL, 6, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 500.00, 500.00, 'PAID', NULL, NULL, '2026-01-29 10:42:00', '2026-01-29 10:42:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-29', 500.00, 'E_WALLET', 'EWAL43008158', NULL, '2026-01-29 17:46:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, 25, NULL, 5, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 200.00, 200.00, 'PAID', NULL, NULL, '2026-05-16 10:38:00', '2026-05-16 10:38:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-16', 90.00, 'BANK_TRANSFER', 'TXN793293741', NULL, '2026-05-16 16:18:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-29', 110.00, 'BANK_TRANSFER', 'TXN611415155', NULL, '2026-05-29 13:42:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 31, NULL, 6, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-07-16 10:02:00', '2026-07-16 10:02:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-16', 220.00, 'BANK_TRANSFER', 'TXN264090245', NULL, '2026-07-16 17:33:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 35, NULL, 6, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 500.00, 500.00, 'PAID', NULL, NULL, '2026-04-15 10:52:00', '2026-04-15 10:52:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-15', 500.00, 'CARD', 'AUTH440161', NULL, '2026-04-15 14:32:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 21, NULL, 4, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-06-21 10:47:00', '2026-06-21 10:47:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-21', 320.00, 'CASH', 'RCPT-20260621-074', NULL, '2026-06-21 12:47:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 11, NULL, 2, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-02-19 10:23:00', '2026-02-19 10:23:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-19', 450.00, 'ONLINE_TRANSFER', 'FPX13329945', NULL, '2026-02-19 10:07:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 13, NULL, 3, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-04-24 10:05:00', '2026-04-24 10:05:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-24', 220.00, 'ONLINE_TRANSFER', 'FPX77046130', NULL, '2026-04-24 09:09:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 21, NULL, 4, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-07-09 10:34:00', '2026-07-09 10:34:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-09', 144.00, 'CARD', 'AUTH926007', NULL, '2026-07-09 17:50:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-11', 176.00, 'BANK_TRANSFER', 'TXN905592857', NULL, '2026-07-11 16:11:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 35, NULL, 6, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 500.00, 500.00, 'PAID', NULL, NULL, '2026-05-19 10:42:00', '2026-05-19 10:42:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-19', 220.00, 'E_WALLET', 'EWAL67955859', NULL, '2026-05-19 13:28:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-21', 280.00, 'CASH', 'RCPT-20260521-080', NULL, '2026-05-21 15:57:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 11, NULL, 2, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-04-06 10:08:00', '2026-04-06 10:08:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-06', 180.00, 'CASH', 'RCPT-20260406-081', NULL, '2026-04-06 11:58:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-14', 270.00, 'CASH', 'RCPT-20260414-082', NULL, '2026-04-14 09:23:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 11, NULL, 2, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-03-28 10:40:00', '2026-03-28 10:40:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-28', 450.00, 'BANK_TRANSFER', 'TXN648683989', NULL, '2026-03-28 17:45:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, 25, NULL, 5, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 200.00, 200.00, 'PAID', NULL, NULL, '2026-01-17 10:01:00', '2026-01-17 10:01:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-17', 200.00, 'ONLINE_TRANSFER', 'FPX64595263', NULL, '2026-01-17 18:46:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 21, NULL, 4, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-05-16 10:53:00', '2026-05-16 10:53:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-16', 320.00, 'E_WALLET', 'EWAL68040853', NULL, '2026-05-16 11:30:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 11, NULL, 2, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-06-03 10:52:00', '2026-06-03 10:52:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-03', 243.00, 'ONLINE_TRANSFER', 'FPX97652585', NULL, '2026-06-03 18:42:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-23', 207.00, 'CASH', 'RCPT-20260623-087', NULL, '2026-06-23 15:50:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 9, NULL, 2, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-04-19 10:47:00', '2026-04-19 10:47:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-19', 360.00, 'ONLINE_TRANSFER', 'FPX48217631', NULL, '2026-04-19 14:08:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, 25, NULL, 5, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 200.00, 200.00, 'PAID', NULL, NULL, '2026-02-09 10:50:00', '2026-02-09 10:50:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-09', 74.00, 'E_WALLET', 'EWAL12369375', NULL, '2026-02-09 12:15:00');
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-28', 126.00, 'BANK_TRANSFER', 'TXN514046192', NULL, '2026-02-28 11:35:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 31, NULL, 6, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-02-25 10:17:00', '2026-02-25 10:17:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-25', 220.00, 'CARD', 'AUTH924961', NULL, '2026-02-25 10:50:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 5, NULL, 1, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-02-19 10:45:00', '2026-02-19 10:45:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-19', 400.00, 'OTHER', 'REF499028', NULL, '2026-02-19 17:20:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 23, NULL, 4, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-06-15 10:30:00', '2026-06-15 10:30:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-15', 400.00, 'BANK_TRANSFER', 'TXN994865249', NULL, '2026-06-15 16:39:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 11, NULL, 2, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-01-24 10:33:00', '2026-01-24 10:33:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-24', 450.00, 'ONLINE_TRANSFER', 'FPX24347347', NULL, '2026-01-24 17:01:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 21, NULL, 4, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-02-19 10:50:00', '2026-02-19 10:50:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-19', 320.00, 'ONLINE_TRANSFER', 'FPX91532223', NULL, '2026-02-19 18:09:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 35, NULL, 6, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 500.00, 500.00, 'PAID', NULL, NULL, '2026-02-09 10:20:00', '2026-02-09 10:20:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-09', 500.00, 'ONLINE_TRANSFER', 'FPX14803951', NULL, '2026-02-09 15:09:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 23, NULL, 4, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-03-04 10:58:00', '2026-03-04 10:58:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-04', 400.00, 'CASH', 'RCPT-20260304-097', NULL, '2026-03-04 14:45:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 33, NULL, 6, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-04-06 10:06:00', '2026-04-06 10:06:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-06', 400.00, 'ONLINE_TRANSFER', 'FPX39339236', NULL, '2026-04-06 15:15:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 35, NULL, 6, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 500.00, 500.00, 'PAID', NULL, NULL, '2026-02-19 10:38:00', '2026-02-19 10:38:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-19', 500.00, 'ONLINE_TRANSFER', 'FPX12919591', NULL, '2026-02-19 15:48:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 9, NULL, 2, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-05-13 10:30:00', '2026-05-13 10:30:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-13', 360.00, 'OTHER', NULL, NULL, '2026-05-13 18:05:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 11, NULL, 2, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-07-15 10:50:00', '2026-07-15 10:50:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-15', 450.00, 'CASH', 'RCPT-20260715-101', NULL, '2026-07-15 18:51:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 23, NULL, 4, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-06-19 10:32:00', '2026-06-19 10:32:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-19', 400.00, 'ONLINE_TRANSFER', 'FPX99186426', NULL, '2026-06-19 13:18:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 9, NULL, 2, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-01-31 10:10:00', '2026-01-31 10:10:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-31', 360.00, 'ONLINE_TRANSFER', 'FPX78121988', NULL, '2026-01-31 12:53:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 23, NULL, 4, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-05-08 10:17:00', '2026-05-08 10:17:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-08', 400.00, 'E_WALLET', 'EWAL89660350', NULL, '2026-05-08 16:58:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 17, NULL, 3, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 500.00, 500.00, 'PAID', NULL, NULL, '2026-03-25 10:34:00', '2026-03-25 10:34:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-25', 500.00, 'BANK_TRANSFER', 'TXN450395753', NULL, '2026-03-25 10:30:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 11, NULL, 2, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-04-25 10:30:00', '2026-04-25 10:30:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-25', 450.00, 'BANK_TRANSFER', 'TXN561616002', NULL, '2026-04-25 09:42:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 31, NULL, 6, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-03-24 10:19:00', '2026-03-24 10:19:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-24', 220.00, 'CARD', 'AUTH615144', NULL, '2026-03-24 10:44:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 15, NULL, 3, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-03-06 10:22:00', '2026-03-06 10:22:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-06', 400.00, 'E_WALLET', 'EWAL39536798', NULL, '2026-03-06 09:12:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 11, NULL, 2, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-06-15 10:19:00', '2026-06-15 10:19:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-15', 450.00, 'BANK_TRANSFER', 'TXN247742759', NULL, '2026-06-15 15:16:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, 27, NULL, 5, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-01-27 10:43:00', '2026-01-27 10:43:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-27', 360.00, 'ONLINE_TRANSFER', 'FPX65013298', NULL, '2026-01-27 15:19:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 15, NULL, 3, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-07-20 10:17:00', '2026-07-20 10:17:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-20', 400.00, 'CARD', 'AUTH435256', NULL, '2026-07-20 10:32:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 3, NULL, 1, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-07-11 10:42:00', '2026-07-11 10:42:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-11', 320.00, 'ONLINE_TRANSFER', 'FPX40360517', NULL, '2026-07-11 13:40:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 23, NULL, 4, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-06-06 10:04:00', '2026-06-06 10:04:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-06', 400.00, 'E_WALLET', 'EWAL91476606', NULL, '2026-06-06 12:38:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 15, NULL, 3, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-05-11 10:27:00', '2026-05-11 10:27:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-11', 400.00, 'CARD', 'AUTH503697', NULL, '2026-05-11 18:14:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 17, NULL, 3, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 500.00, 500.00, 'PAID', NULL, NULL, '2026-02-24 10:03:00', '2026-02-24 10:03:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-24', 500.00, 'ONLINE_TRANSFER', 'FPX96015027', NULL, '2026-02-24 09:33:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 9, NULL, 2, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-02-01 10:16:00', '2026-02-01 10:16:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-01', 360.00, 'CASH', 'RCPT-20260201-116', NULL, '2026-02-01 15:28:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 31, NULL, 6, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-01-24 10:59:00', '2026-01-24 10:59:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-24', 220.00, 'CASH', 'RCPT-20260124-117', NULL, '2026-01-24 13:21:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 23, NULL, 4, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-07-19 10:35:00', '2026-07-19 10:35:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-19', 400.00, 'ONLINE_TRANSFER', 'FPX20549063', NULL, '2026-07-19 17:15:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, 27, NULL, 5, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-07-26 10:56:00', '2026-07-26 10:56:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-26', 360.00, 'ONLINE_TRANSFER', 'FPX44123516', NULL, '2026-07-26 09:46:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 21, NULL, 4, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 320.00, 320.00, 'PAID', NULL, NULL, '2026-02-01 10:31:00', '2026-02-01 10:31:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-01', 320.00, 'BANK_TRANSFER', 'TXN286916733', NULL, '2026-02-01 12:48:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 35, NULL, 6, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 500.00, 500.00, 'PAID', NULL, NULL, '2026-02-10 10:44:00', '2026-02-10 10:44:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-10', 500.00, 'CARD', 'AUTH843492', NULL, '2026-02-10 15:44:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 11, NULL, 2, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-02-06 10:15:00', '2026-02-06 10:15:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-06', 450.00, 'CARD', 'AUTH152380', NULL, '2026-02-06 16:41:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 7, NULL, 2, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 200.00, 200.00, 'PAID', NULL, NULL, '2026-06-01 10:09:00', '2026-06-01 10:09:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-01', 200.00, 'ONLINE_TRANSFER', 'FPX97187091', NULL, '2026-06-01 13:27:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 1, NULL, 1, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 180.00, 180.00, 'PAID', NULL, NULL, '2026-06-12 10:07:00', '2026-06-12 10:07:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-12', 180.00, 'BANK_TRANSFER', 'TXN559175988', NULL, '2026-06-12 10:00:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 31, NULL, 6, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-02-18 10:33:00', '2026-02-18 10:33:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-18', 220.00, 'ONLINE_TRANSFER', 'FPX70608556', NULL, '2026-02-18 11:32:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 33, NULL, 6, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-02-03 10:47:00', '2026-02-03 10:47:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-03', 400.00, 'OTHER', 'REF377512', NULL, '2026-02-03 15:27:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 1, NULL, 1, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 180.00, 180.00, 'PAID', NULL, NULL, '2026-04-03 10:30:00', '2026-04-03 10:30:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-03', 180.00, 'OTHER', 'REF626060', NULL, '2026-04-03 18:08:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 33, NULL, 6, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-06-28 10:27:00', '2026-06-28 10:27:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-28', 400.00, 'BANK_TRANSFER', 'TXN880338398', NULL, '2026-06-28 12:38:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 31, NULL, 6, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-07-25 10:59:00', '2026-07-25 10:59:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-25', 220.00, 'CASH', 'RCPT-20260725-129', NULL, '2026-07-25 17:24:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 1, NULL, 1, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 180.00, 180.00, 'PAID', NULL, NULL, '2026-04-04 10:17:00', '2026-04-04 10:17:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-04', 180.00, 'BANK_TRANSFER', 'TXN574241621', NULL, '2026-04-04 10:00:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 11, NULL, 2, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-07-12 10:30:00', '2026-07-12 10:30:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-12', 450.00, 'E_WALLET', 'EWAL86423905', NULL, '2026-07-12 09:52:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 5, NULL, 1, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-04-01 10:18:00', '2026-04-01 10:18:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-01', 400.00, 'ONLINE_TRANSFER', 'FPX78104627', NULL, '2026-04-01 09:53:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 19, NULL, 4, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 180.00, 180.00, 'PAID', NULL, NULL, '2026-05-11 10:13:00', '2026-05-11 10:13:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-11', 180.00, 'ONLINE_TRANSFER', 'FPX83532394', NULL, '2026-05-11 17:12:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 11, NULL, 2, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-07-25 10:06:00', '2026-07-25 10:06:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-25', 450.00, 'BANK_TRANSFER', 'TXN898675278', NULL, '2026-07-25 13:23:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, 27, NULL, 5, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-04-28 10:33:00', '2026-04-28 10:33:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-28', 360.00, 'CASH', 'RCPT-20260428-135', NULL, '2026-04-28 12:55:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 15, NULL, 3, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-04-18 10:27:00', '2026-04-18 10:27:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-18', 400.00, 'ONLINE_TRANSFER', 'FPX29374988', NULL, '2026-04-18 10:41:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 13, NULL, 3, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-02-27 10:57:00', '2026-02-27 10:57:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-27', 220.00, 'BANK_TRANSFER', 'TXN957732540', NULL, '2026-02-27 12:07:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 7, NULL, 2, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 200.00, 200.00, 'PAID', NULL, NULL, '2026-01-09 10:45:00', '2026-01-09 10:45:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-09', 200.00, 'BANK_TRANSFER', 'TXN303015451', NULL, '2026-01-09 11:41:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 15, NULL, 3, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-05-07 10:45:00', '2026-05-07 10:45:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-07', 400.00, 'BANK_TRANSFER', 'TXN176801246', NULL, '2026-05-07 17:02:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 15, NULL, 3, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-05-14 10:23:00', '2026-05-14 10:23:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-14', 400.00, 'ONLINE_TRANSFER', 'FPX88059912', NULL, '2026-05-14 11:51:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 17, NULL, 3, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 500.00, 500.00, 'PAID', NULL, NULL, '2026-05-16 10:33:00', '2026-05-16 10:33:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-16', 500.00, 'ONLINE_TRANSFER', 'FPX70094731', NULL, '2026-05-16 17:32:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 1, NULL, 1, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 180.00, 180.00, 'PAID', NULL, NULL, '2026-03-14 10:53:00', '2026-03-14 10:53:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-14', 180.00, 'ONLINE_TRANSFER', 'FPX39557121', NULL, '2026-03-14 18:15:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, 29, NULL, 5, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-04-01 10:12:00', '2026-04-01 10:12:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-01', 450.00, 'CARD', 'AUTH189005', NULL, '2026-04-01 09:40:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 9, NULL, 2, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-05-03 10:44:00', '2026-05-03 10:44:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-03', 360.00, 'CARD', 'AUTH809698', NULL, '2026-05-03 09:52:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, 5, NULL, 1, NULL, NULL, '2026-05-01', '2026-05-31', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-05-01 10:46:00', '2026-05-01 10:46:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-01', 400.00, 'E_WALLET', 'EWAL96291505', NULL, '2026-05-01 16:09:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 9, NULL, 2, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-03-16 10:18:00', '2026-03-16 10:18:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-16', 360.00, 'CASH', 'RCPT-20260316-146', NULL, '2026-03-16 16:34:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 9, NULL, 2, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-02-26 10:46:00', '2026-02-26 10:46:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-26', 360.00, 'ONLINE_TRANSFER', 'FPX54397823', NULL, '2026-02-26 18:26:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 33, NULL, 6, NULL, NULL, '2026-01-01', '2026-01-31', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-01-04 10:00:00', '2026-01-04 10:00:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-04', 400.00, 'BANK_TRANSFER', 'TXN147871522', NULL, '2026-01-04 13:24:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 31, NULL, 6, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-04-22 10:08:00', '2026-04-22 10:08:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-22', 220.00, 'BANK_TRANSFER', 'TXN380228555', NULL, '2026-04-22 18:48:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, 7, NULL, 2, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 200.00, 200.00, 'PAID', NULL, NULL, '2026-04-12 10:02:00', '2026-04-12 10:02:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-12', 200.00, 'CASH', 'RCPT-20260412-150', NULL, '2026-04-12 14:56:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 13, NULL, 3, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-04-28 10:48:00', '2026-04-28 10:48:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-28', 220.00, 'CASH', 'RCPT-20260428-151', NULL, '2026-04-28 14:08:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, 15, NULL, 3, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-02-19 10:08:00', '2026-02-19 10:08:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-19', 400.00, 'ONLINE_TRANSFER', 'FPX12093447', NULL, '2026-02-19 11:29:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 31, NULL, 6, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-03-22 10:22:00', '2026-03-22 10:22:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-22', 220.00, 'BANK_TRANSFER', 'TXN129915221', NULL, '2026-03-22 18:22:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 31, NULL, 6, NULL, NULL, '2026-03-01', '2026-03-31', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-03-30 10:55:00', '2026-03-30 10:55:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-30', 220.00, 'CARD', 'AUTH829599', NULL, '2026-03-30 15:24:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, 27, NULL, 5, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 360.00, 360.00, 'PAID', NULL, NULL, '2026-07-07 10:23:00', '2026-07-07 10:23:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-07', 360.00, 'BANK_TRANSFER', 'TXN521055709', NULL, '2026-07-07 16:33:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 23, NULL, 4, NULL, NULL, '2026-02-01', '2026-02-28', 'MONTHLY', 400.00, 400.00, 'PAID', NULL, NULL, '2026-02-14 10:58:00', '2026-02-14 10:58:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-14', 400.00, 'ONLINE_TRANSFER', 'FPX44003788', NULL, '2026-02-14 12:25:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, 19, NULL, 4, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 180.00, 180.00, 'PAID', NULL, NULL, '2026-06-08 10:02:00', '2026-06-08 10:02:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-08', 180.00, 'CASH', 'RCPT-20260608-157', NULL, '2026-06-08 17:39:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, 11, NULL, 2, NULL, NULL, '2026-07-01', '2026-07-31', 'MONTHLY', 450.00, 450.00, 'PAID', NULL, NULL, '2026-07-12 10:15:00', '2026-07-12 10:15:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-12', 450.00, 'BANK_TRANSFER', 'TXN371134422', NULL, '2026-07-12 16:45:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 31, NULL, 6, NULL, NULL, '2026-06-01', '2026-06-30', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-06-30 10:37:00', '2026-06-30 10:37:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-30', 220.00, 'BANK_TRANSFER', 'TXN188416095', NULL, '2026-06-30 17:50:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, 31, NULL, 6, NULL, NULL, '2026-04-01', '2026-04-30', 'MONTHLY', 220.00, 220.00, 'PAID', NULL, NULL, '2026-04-03 10:19:00', '2026-04-03 10:19:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-03', 220.00, 'CASH', 'RCPT-20260403-160', NULL, '2026-04-03 14:30:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, NULL, NULL, NULL, 'HSK 2', 6, '2026-05-01', '2026-05-31', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-05-02 10:23:00', '2026-05-02 10:23:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-02', 200.00, 'E_WALLET', 'EWAL89159140', NULL, '2026-05-02 16:37:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, NULL, NULL, NULL, 'HSK 4 & HSKK 2', 8, '2026-05-01', '2026-05-31', 'ONE_TIME', 420.00, 420.00, 'PAID', NULL, NULL, '2026-05-08 10:47:00', '2026-05-08 10:47:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-08', 420.00, 'ONLINE_TRANSFER', 'FPX74351341', NULL, '2026-05-08 18:15:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, NULL, NULL, NULL, 'HSK 2', 6, '2026-05-01', '2026-05-31', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-05-19 10:15:00', '2026-05-19 10:15:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-19', 200.00, 'BANK_TRANSFER', 'TXN568118799', NULL, '2026-05-19 10:07:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, NULL, NULL, NULL, 'HSK 4 & HSKK 2', 8, '2026-06-01', '2026-06-30', 'ONE_TIME', 420.00, 420.00, 'PAID', NULL, NULL, '2026-06-13 10:13:00', '2026-06-13 10:13:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-13', 420.00, 'CARD', 'AUTH981256', NULL, '2026-06-13 10:28:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'HSK 2', 6, '2026-06-01', '2026-06-30', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-06-09 10:04:00', '2026-06-09 10:04:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-09', 200.00, 'CASH', 'RCPT-20260609-165', NULL, '2026-06-09 14:05:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'HSK 3 & HSKK 1', 7, '2026-04-01', '2026-04-30', 'ONE_TIME', 350.00, 350.00, 'PAID', NULL, NULL, '2026-04-30 10:33:00', '2026-04-30 10:33:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-30', 350.00, 'CARD', 'AUTH345611', NULL, '2026-04-30 18:57:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, NULL, NULL, NULL, 'HSK 4 & HSKK 2', 8, '2026-05-01', '2026-05-31', 'ONE_TIME', 420.00, 420.00, 'PAID', NULL, NULL, '2026-05-10 10:39:00', '2026-05-10 10:39:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-10', 420.00, 'CARD', 'AUTH976906', NULL, '2026-05-10 10:34:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'HSK 2', 6, '2026-02-01', '2026-02-28', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-02-07 10:16:00', '2026-02-07 10:16:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-07', 200.00, 'ONLINE_TRANSFER', 'FPX86290984', NULL, '2026-02-07 09:08:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, NULL, NULL, NULL, 'HSK 3 & HSKK 1', 7, '2026-04-01', '2026-04-30', 'ONE_TIME', 350.00, 350.00, 'PAID', NULL, NULL, '2026-04-29 10:38:00', '2026-04-29 10:38:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-29', 350.00, 'ONLINE_TRANSFER', 'FPX69424081', NULL, '2026-04-29 15:37:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'HSK 3 & HSKK 1', 7, '2026-02-01', '2026-02-28', 'ONE_TIME', 350.00, 350.00, 'PAID', NULL, NULL, '2026-02-05 10:14:00', '2026-02-05 10:14:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-05', 350.00, 'CARD', 'AUTH408349', NULL, '2026-02-05 10:47:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, NULL, NULL, NULL, 'HSK 3 & HSKK 1', 7, '2026-02-01', '2026-02-28', 'ONE_TIME', 350.00, 350.00, 'PAID', NULL, NULL, '2026-02-13 10:03:00', '2026-02-13 10:03:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-13', 350.00, 'CARD', 'AUTH459099', NULL, '2026-02-13 11:42:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'HSK 2', 6, '2026-06-01', '2026-06-30', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-06-26 10:33:00', '2026-06-26 10:33:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-26', 200.00, 'CARD', 'AUTH132236', NULL, '2026-06-26 09:58:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, NULL, NULL, NULL, 'HSK 2', 6, '2026-04-01', '2026-04-30', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-04-09 10:55:00', '2026-04-09 10:55:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-09', 200.00, 'ONLINE_TRANSFER', 'FPX59195046', NULL, '2026-04-09 15:56:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, NULL, NULL, NULL, 'HSK 3 & HSKK 1', 7, '2026-01-01', '2026-01-31', 'ONE_TIME', 350.00, 350.00, 'PAID', NULL, NULL, '2026-01-17 10:14:00', '2026-01-17 10:14:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-17', 350.00, 'ONLINE_TRANSFER', 'FPX71423258', NULL, '2026-01-17 16:33:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, NULL, NULL, NULL, 'HSK 1', 5, '2026-02-01', '2026-02-28', 'ONE_TIME', 170.00, 170.00, 'PAID', NULL, NULL, '2026-02-17 10:36:00', '2026-02-17 10:36:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-17', 170.00, 'BANK_TRANSFER', 'TXN775252379', NULL, '2026-02-17 10:21:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, NULL, NULL, NULL, 'HSK 4 & HSKK 2', 8, '2026-06-01', '2026-06-30', 'ONE_TIME', 420.00, 420.00, 'PAID', NULL, NULL, '2026-06-26 10:46:00', '2026-06-26 10:46:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-26', 420.00, 'BANK_TRANSFER', 'TXN630397256', NULL, '2026-06-26 16:40:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'HSK 2', 6, '2026-04-01', '2026-04-30', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-04-28 10:29:00', '2026-04-28 10:29:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-28', 200.00, 'CARD', 'AUTH605907', NULL, '2026-04-28 11:16:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'HSK 2', 6, '2026-02-01', '2026-02-28', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-02-12 10:16:00', '2026-02-12 10:16:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-12', 200.00, 'CASH', 'RCPT-20260212-178', NULL, '2026-02-12 14:21:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, NULL, NULL, NULL, 'HSK 4 & HSKK 2', 8, '2026-06-01', '2026-06-30', 'ONE_TIME', 420.00, 420.00, 'PAID', NULL, NULL, '2026-06-20 10:17:00', '2026-06-20 10:17:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-20', 420.00, 'CASH', 'RCPT-20260620-179', NULL, '2026-06-20 17:56:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, NULL, NULL, NULL, 'HSK 3 & HSKK 1', 7, '2026-04-01', '2026-04-30', 'ONE_TIME', 350.00, 350.00, 'PAID', NULL, NULL, '2026-04-23 10:43:00', '2026-04-23 10:43:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-04-23', 350.00, 'BANK_TRANSFER', 'TXN130307643', NULL, '2026-04-23 11:06:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'HSK 2', 6, '2026-02-01', '2026-02-28', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-02-06 10:33:00', '2026-02-06 10:33:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-06', 200.00, 'ONLINE_TRANSFER', 'FPX21919407', NULL, '2026-02-06 12:33:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, NULL, NULL, NULL, 'HSK 1', 5, '2026-01-01', '2026-01-31', 'ONE_TIME', 170.00, 170.00, 'PAID', NULL, NULL, '2026-01-30 10:03:00', '2026-01-30 10:03:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-30', 170.00, 'BANK_TRANSFER', 'TXN640020930', NULL, '2026-01-30 12:27:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (8, NULL, NULL, NULL, NULL, 'HSK 4 & HSKK 2', 8, '2026-03-01', '2026-03-31', 'ONE_TIME', 420.00, 420.00, 'PAID', NULL, NULL, '2026-03-31 10:53:00', '2026-03-31 10:53:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-31', 420.00, 'ONLINE_TRANSFER', 'FPX78361399', NULL, '2026-03-31 14:56:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, NULL, NULL, NULL, 'HSK 1', 5, '2026-06-01', '2026-06-30', 'ONE_TIME', 170.00, 170.00, 'PAID', NULL, NULL, '2026-06-06 10:20:00', '2026-06-06 10:20:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-06', 170.00, 'CARD', 'AUTH135631', NULL, '2026-06-06 15:34:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'HSK 3 & HSKK 1', 7, '2026-07-01', '2026-07-31', 'ONE_TIME', 350.00, 350.00, 'PAID', NULL, NULL, '2026-07-15 10:58:00', '2026-07-15 10:58:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-15', 350.00, 'E_WALLET', 'EWAL75985523', NULL, '2026-07-15 10:06:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, NULL, NULL, NULL, 'HSK 1', 5, '2026-01-01', '2026-01-31', 'ONE_TIME', 170.00, 170.00, 'PAID', NULL, NULL, '2026-01-18 10:12:00', '2026-01-18 10:12:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-01-18', 170.00, 'BANK_TRANSFER', 'TXN784189788', NULL, '2026-01-18 10:30:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'HSK 3 & HSKK 1', 7, '2026-05-01', '2026-05-31', 'ONE_TIME', 350.00, 350.00, 'PAID', NULL, NULL, '2026-05-02 10:34:00', '2026-05-02 10:34:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-02', 350.00, 'BANK_TRANSFER', 'TXN485691923', NULL, '2026-05-02 18:46:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, NULL, NULL, NULL, 'HSK 1', 5, '2026-02-01', '2026-02-28', 'ONE_TIME', 170.00, 170.00, 'PAID', NULL, NULL, '2026-02-24 10:23:00', '2026-02-24 10:23:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-24', 170.00, 'CARD', 'AUTH813142', NULL, '2026-02-24 15:14:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'HSK 2', 6, '2026-02-01', '2026-02-28', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-02-27 10:02:00', '2026-02-27 10:02:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-27', 200.00, 'ONLINE_TRANSFER', 'FPX61900771', NULL, '2026-02-27 16:02:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, NULL, NULL, NULL, 'HSK 2', 6, '2026-06-01', '2026-06-30', 'ONE_TIME', 200.00, 200.00, 'PAID', NULL, NULL, '2026-06-26 10:47:00', '2026-06-26 10:47:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-26', 200.00, 'BANK_TRANSFER', 'TXN497308979', NULL, '2026-06-26 12:16:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (9, NULL, NULL, NULL, NULL, 'Materials - Great Wall Chinese', 3, '2026-07-01', '2026-07-31', 'ONE_TIME', 124.00, 124.00, 'PAID', NULL, NULL, '2026-07-22 10:05:00', '2026-07-22 10:05:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-22', 124.00, 'BANK_TRANSFER', 'TXN992368016', NULL, '2026-07-22 09:13:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, NULL, NULL, NULL, 'Materials - Odonata', 4, '2026-02-01', '2026-02-28', 'ONE_TIME', 70.00, 70.00, 'PAID', NULL, NULL, '2026-02-23 10:38:00', '2026-02-23 10:38:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-23', 70.00, 'CASH', 'RCPT-20260223-192', NULL, '2026-02-23 15:22:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (5, NULL, NULL, NULL, NULL, 'Materials - Odonata', 4, '2026-02-01', '2026-02-28', 'ONE_TIME', 70.00, 70.00, 'PAID', NULL, NULL, '2026-02-19 10:41:00', '2026-02-19 10:41:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-02-19', 70.00, 'ONLINE_TRANSFER', 'FPX64236122', NULL, '2026-02-19 11:55:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, NULL, NULL, NULL, 'Materials - Great Wall Chinese', 3, '2026-07-01', '2026-07-31', 'ONE_TIME', 124.00, 124.00, 'PAID', NULL, NULL, '2026-07-01 10:33:00', '2026-07-01 10:33:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-01', 124.00, 'ONLINE_TRANSFER', 'FPX28140190', NULL, '2026-07-01 18:38:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, NULL, NULL, NULL, 'Materials - Odonata', 4, '2026-03-01', '2026-03-31', 'ONE_TIME', 70.00, 70.00, 'PAID', NULL, NULL, '2026-03-27 10:31:00', '2026-03-27 10:31:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-27', 70.00, 'CASH', 'RCPT-20260327-195', NULL, '2026-03-27 09:16:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, NULL, NULL, NULL, 'Materials - Odonata', 4, '2026-03-01', '2026-03-31', 'ONE_TIME', 70.00, 70.00, 'PAID', NULL, NULL, '2026-03-17 10:17:00', '2026-03-17 10:17:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-17', 70.00, 'BANK_TRANSFER', 'TXN496646000', NULL, '2026-03-17 17:14:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (10, NULL, NULL, NULL, NULL, 'Materials - Great Wall Chinese', 3, '2026-06-01', '2026-06-30', 'ONE_TIME', 124.00, 124.00, 'PAID', NULL, NULL, '2026-06-23 10:09:00', '2026-06-23 10:09:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-06-23', 124.00, 'ONLINE_TRANSFER', 'FPX95776326', NULL, '2026-06-23 16:01:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (4, NULL, NULL, NULL, NULL, 'Materials - Great Wall Chinese', 3, '2026-05-01', '2026-05-31', 'ONE_TIME', 124.00, 124.00, 'PAID', NULL, NULL, '2026-05-25 10:48:00', '2026-05-25 10:48:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-05-25', 124.00, 'ONLINE_TRANSFER', 'FPX65313947', NULL, '2026-05-25 18:02:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (6, NULL, NULL, NULL, NULL, 'Materials - Odonata', 4, '2026-07-01', '2026-07-31', 'ONE_TIME', 70.00, 70.00, 'PAID', NULL, NULL, '2026-07-04 10:29:00', '2026-07-04 10:29:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-07-04', 70.00, 'ONLINE_TRANSFER', 'FPX15990308', NULL, '2026-07-04 17:55:00');

INSERT INTO student_class_payments (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id, billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date, remarks, created_at, updated_at) VALUES (7, NULL, NULL, NULL, NULL, 'Materials - Odonata', 4, '2026-03-01', '2026-03-31', 'ONE_TIME', 70.00, 70.00, 'PAID', NULL, NULL, '2026-03-05 10:26:00', '2026-03-05 10:26:00');
SET @scp_id = LAST_INSERT_ID();
INSERT INTO payment_transactions (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks, created_at) VALUES (@scp_id, '2026-03-05', 70.00, 'ONLINE_TRANSFER', 'FPX39896459', NULL, '2026-03-05 16:42:00');

COMMIT;

-- Generated: 180 invoices (student_class_payments), 200 transactions (payment_transactions).
