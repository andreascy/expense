<?php
/**
 * Schema and seed data for the native accounting ledger and Cyprus payroll.
 * Runs once per schema version (tracked with PRAGMA user_version).
 */

const BOOKS_SCHEMA_VERSION = 3;

function initBooksSchema(PDO $pdo): void
{
    $current = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($current >= BOOKS_SCHEMA_VERSION) return;

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS acc_accounts (
            id               INTEGER PRIMARY KEY AUTOINCREMENT,
            code             TEXT    NOT NULL UNIQUE,
            name             TEXT    NOT NULL,
            type             TEXT    NOT NULL,              -- asset | liability | equity | income | expense
            subtype          TEXT    NOT NULL,              -- report grouping, see Ledger::SUBTYPES
            system_key       TEXT    UNIQUE,                -- accounts the software posts to automatically
            is_bank          INTEGER NOT NULL DEFAULT 0,
            iban             TEXT    NOT NULL DEFAULT '',
            default_tax_code TEXT    NOT NULL DEFAULT '',
            description      TEXT    NOT NULL DEFAULT '',
            active           INTEGER NOT NULL DEFAULT 1,
            created_at       TEXT    NOT NULL DEFAULT (datetime('now'))
        );

        CREATE TABLE IF NOT EXISTS acc_tax_codes (
            code       TEXT PRIMARY KEY,
            name       TEXT    NOT NULL,
            rate       REAL    NOT NULL DEFAULT 0,
            direction  TEXT    NOT NULL,                    -- sales | purchases
            vat_type   TEXT    NOT NULL,                    -- see Ledger::VAT_TYPES
            active     INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE IF NOT EXISTS acc_contacts (
            id                 INTEGER PRIMARY KEY AUTOINCREMENT,
            kind               TEXT    NOT NULL DEFAULT 'customer',   -- customer | supplier | both
            name               TEXT    NOT NULL,
            vat_number         TEXT    NOT NULL DEFAULT '',
            tic                TEXT    NOT NULL DEFAULT '',
            email              TEXT    NOT NULL DEFAULT '',
            phone              TEXT    NOT NULL DEFAULT '',
            address            TEXT    NOT NULL DEFAULT '',
            city               TEXT    NOT NULL DEFAULT '',
            postal_code        TEXT    NOT NULL DEFAULT '',
            country            TEXT    NOT NULL DEFAULT 'CY',
            payment_terms      INTEGER NOT NULL DEFAULT 30,
            default_account_id INTEGER,
            default_tax_code   TEXT    NOT NULL DEFAULT '',
            notes              TEXT    NOT NULL DEFAULT '',
            active             INTEGER NOT NULL DEFAULT 1,
            created_at         TEXT    NOT NULL DEFAULT (datetime('now'))
        );

        CREATE TABLE IF NOT EXISTS acc_journals (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            number      TEXT    NOT NULL UNIQUE,
            date        TEXT    NOT NULL,
            type        TEXT    NOT NULL,          -- manual | opening | sales | purchase | bank | payment | transfer | payroll | vat | reversal
            memo        TEXT    NOT NULL DEFAULT '',
            reference   TEXT    NOT NULL DEFAULT '',
            source_type TEXT,
            source_id   INTEGER,
            status      TEXT    NOT NULL DEFAULT 'posted',   -- posted | reversed
            reversal_of INTEGER,
            reversed_by INTEGER,
            created_by  INTEGER,
            created_at  TEXT    NOT NULL DEFAULT (datetime('now'))
        );
        CREATE INDEX IF NOT EXISTS idx_acc_journals_date ON acc_journals(date);
        CREATE INDEX IF NOT EXISTS idx_acc_journals_source ON acc_journals(source_type, source_id);

        CREATE TABLE IF NOT EXISTS acc_journal_lines (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            journal_id  INTEGER NOT NULL REFERENCES acc_journals(id),
            account_id  INTEGER NOT NULL REFERENCES acc_accounts(id),
            contact_id  INTEGER,
            description TEXT    NOT NULL DEFAULT '',
            debit       REAL    NOT NULL DEFAULT 0,
            credit      REAL    NOT NULL DEFAULT 0,
            tax_code    TEXT,                  -- set on the net line of a taxable transaction
            tax_base    REAL    NOT NULL DEFAULT 0,   -- signed net value for VAT reporting
            tax_amount  REAL    NOT NULL DEFAULT 0    -- signed VAT for VAT reporting
        );
        CREATE INDEX IF NOT EXISTS idx_acc_jl_journal ON acc_journal_lines(journal_id);
        CREATE INDEX IF NOT EXISTS idx_acc_jl_account ON acc_journal_lines(account_id);

        CREATE TABLE IF NOT EXISTS acc_documents (
            id                  INTEGER PRIMARY KEY AUTOINCREMENT,
            doc_type            TEXT    NOT NULL,   -- sales_invoice | sales_credit | purchase_bill | purchase_credit | bank_spend | bank_receive
            number              TEXT    NOT NULL DEFAULT '',
            contact_id          INTEGER,
            bank_account_id     INTEGER,
            issue_date          TEXT    NOT NULL,
            due_date            TEXT    NOT NULL DEFAULT '',
            reference           TEXT    NOT NULL DEFAULT '',
            notes               TEXT    NOT NULL DEFAULT '',
            amounts_include_vat INTEGER NOT NULL DEFAULT 0,
            subtotal            REAL    NOT NULL DEFAULT 0,
            vat_total           REAL    NOT NULL DEFAULT 0,
            total               REAL    NOT NULL DEFAULT 0,
            amount_paid         REAL    NOT NULL DEFAULT 0,
            status              TEXT    NOT NULL DEFAULT 'draft',   -- draft | posted | paid | void
            journal_id          INTEGER,
            related_id          INTEGER,
            created_by          INTEGER,
            created_at          TEXT    NOT NULL DEFAULT (datetime('now')),
            updated_at          TEXT    NOT NULL DEFAULT (datetime('now'))
        );
        CREATE INDEX IF NOT EXISTS idx_acc_docs_type ON acc_documents(doc_type, status);

        CREATE TABLE IF NOT EXISTS acc_document_lines (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            document_id  INTEGER NOT NULL REFERENCES acc_documents(id) ON DELETE CASCADE,
            sort         INTEGER NOT NULL DEFAULT 0,
            description  TEXT    NOT NULL DEFAULT '',
            account_id   INTEGER NOT NULL,
            quantity     REAL    NOT NULL DEFAULT 1,
            unit_price   REAL    NOT NULL DEFAULT 0,
            discount_pct REAL    NOT NULL DEFAULT 0,
            tax_code     TEXT    NOT NULL DEFAULT '',
            net          REAL    NOT NULL DEFAULT 0,
            vat          REAL    NOT NULL DEFAULT 0,
            total        REAL    NOT NULL DEFAULT 0
        );

        CREATE TABLE IF NOT EXISTS acc_payments (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            document_id     INTEGER NOT NULL REFERENCES acc_documents(id),
            date            TEXT    NOT NULL,
            bank_account_id INTEGER NOT NULL,
            amount          REAL    NOT NULL,
            reference       TEXT    NOT NULL DEFAULT '',
            journal_id      INTEGER,
            status          TEXT    NOT NULL DEFAULT 'posted',   -- posted | reversed
            created_by      INTEGER,
            created_at      TEXT    NOT NULL DEFAULT (datetime('now'))
        );

        CREATE TABLE IF NOT EXISTS acc_vat_returns (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            period_from TEXT NOT NULL,
            period_to   TEXT NOT NULL,
            boxes_json  TEXT NOT NULL,
            journal_id  INTEGER,
            filed_at    TEXT NOT NULL DEFAULT (datetime('now')),
            created_by  INTEGER
        );

        CREATE TABLE IF NOT EXISTS pr_employees (
            id                      INTEGER PRIMARY KEY AUTOINCREMENT,
            code                    TEXT    NOT NULL UNIQUE,
            first_name              TEXT    NOT NULL,
            last_name               TEXT    NOT NULL,
            id_number               TEXT    NOT NULL DEFAULT '',   -- ID card / ARC
            tic                     TEXT    NOT NULL DEFAULT '',   -- Tax Identification Code
            si_number               TEXT    NOT NULL DEFAULT '',   -- Social Insurance number
            birth_date              TEXT    NOT NULL DEFAULT '',
            email                   TEXT    NOT NULL DEFAULT '',
            phone                   TEXT    NOT NULL DEFAULT '',
            address                 TEXT    NOT NULL DEFAULT '',
            iban                    TEXT    NOT NULL DEFAULT '',
            bank_name               TEXT    NOT NULL DEFAULT '',
            position                TEXT    NOT NULL DEFAULT '',
            department              TEXT    NOT NULL DEFAULT '',
            start_date              TEXT    NOT NULL,
            end_date                TEXT    NOT NULL DEFAULT '',
            basic_salary            REAL    NOT NULL DEFAULT 0,    -- monthly gross basic
            fixed_allowance         REAL    NOT NULL DEFAULT 0,    -- monthly recurring taxable allowance
            thirteenth_salary       INTEGER NOT NULL DEFAULT 1,
            pf_employee_pct         REAL    NOT NULL DEFAULT 0,    -- provident fund, % of basic
            pf_employer_pct         REAL    NOT NULL DEFAULT 0,
            life_insurance_annual   REAL    NOT NULL DEFAULT 0,
            other_annual_deductions REAL    NOT NULL DEFAULT 0,    -- other deductions declared by the employee
            td59_children           REAL    NOT NULL DEFAULT 0,    -- 2026 reform: child deduction claimed on T.D.59 (EUR/year)
            td59_housing            REAL    NOT NULL DEFAULT 0,    -- 2026 reform: main-residence loan interest or rent (EUR/year)
            td59_green              REAL    NOT NULL DEFAULT 0,    -- 2026 reform: energy upgrades / EV (EUR/year)
            tax_exemption           TEXT    NOT NULL DEFAULT 'none', -- none | 20 | 50
            opening_year            INTEGER,
            opening_gross           REAL    NOT NULL DEFAULT 0,    -- YTD figures from before this system
            opening_tax             REAL    NOT NULL DEFAULT 0,
            opening_contribs        REAL    NOT NULL DEFAULT 0,
            active                  INTEGER NOT NULL DEFAULT 1,
            notes                   TEXT    NOT NULL DEFAULT '',
            created_at              TEXT    NOT NULL DEFAULT (datetime('now')),
            updated_at              TEXT    NOT NULL DEFAULT (datetime('now'))
        );

        CREATE TABLE IF NOT EXISTS pr_years (
            year        INTEGER PRIMARY KEY,
            params_json TEXT NOT NULL,
            updated_at  TEXT NOT NULL DEFAULT (datetime('now'))
        );

        CREATE TABLE IF NOT EXISTS pr_runs (
            id                 INTEGER PRIMARY KEY AUTOINCREMENT,
            period             TEXT    NOT NULL,               -- YYYY-MM
            run_type           TEXT    NOT NULL DEFAULT 'regular',  -- regular | thirteenth
            pay_date           TEXT    NOT NULL,
            status             TEXT    NOT NULL DEFAULT 'draft',    -- draft | approved | paid
            journal_id         INTEGER,
            payment_journal_id INTEGER,
            warnings           TEXT    NOT NULL DEFAULT '',
            notes              TEXT    NOT NULL DEFAULT '',
            created_by         INTEGER,
            created_at         TEXT    NOT NULL DEFAULT (datetime('now')),
            approved_at        TEXT,
            UNIQUE(period, run_type)
        );

        CREATE TABLE IF NOT EXISTS pr_run_lines (
            id                 INTEGER PRIMARY KEY AUTOINCREMENT,
            run_id             INTEGER NOT NULL REFERENCES pr_runs(id) ON DELETE CASCADE,
            employee_id        INTEGER NOT NULL REFERENCES pr_employees(id),
            basic              REAL NOT NULL DEFAULT 0,
            allowance          REAL NOT NULL DEFAULT 0,
            overtime           REAL NOT NULL DEFAULT 0,
            bonus              REAL NOT NULL DEFAULT 0,
            other_taxable      REAL NOT NULL DEFAULT 0,
            reimbursement      REAL NOT NULL DEFAULT 0,
            other_deduction    REAL NOT NULL DEFAULT 0,
            gross              REAL NOT NULL DEFAULT 0,
            si_insurable       REAL NOT NULL DEFAULT 0,
            si_employee        REAL NOT NULL DEFAULT 0,
            si_employer        REAL NOT NULL DEFAULT 0,
            gesy_base          REAL NOT NULL DEFAULT 0,
            gesy_employee      REAL NOT NULL DEFAULT 0,
            gesy_employer      REAL NOT NULL DEFAULT 0,
            scf                REAL NOT NULL DEFAULT 0,
            redundancy         REAL NOT NULL DEFAULT 0,
            hrda               REAL NOT NULL DEFAULT 0,
            holiday_fund       REAL NOT NULL DEFAULT 0,
            pf_employee        REAL NOT NULL DEFAULT 0,
            pf_employer        REAL NOT NULL DEFAULT 0,
            income_tax         REAL NOT NULL DEFAULT 0,
            net_pay            REAL NOT NULL DEFAULT 0,
            employer_cost      REAL NOT NULL DEFAULT 0,
            calc_json          TEXT NOT NULL DEFAULT '{}',
            UNIQUE(run_id, employee_id)
        );
    ");

    migrateBooksSchema($pdo, $current);
    seedChartOfAccounts($pdo);
    seedTaxCodes($pdo);
    seedPayrollYears($pdo);
    seedBooksSettings($pdo);

    $pdo->exec('PRAGMA user_version = ' . BOOKS_SCHEMA_VERSION);
}

/** Upgrades databases created by an earlier schema version. */
function migrateBooksSchema(PDO $pdo, int $from): void
{
    $cols = $pdo->query('PRAGMA table_info(pr_employees)')->fetchAll(PDO::FETCH_COLUMN, 1);
    foreach (['td59_children', 'td59_housing', 'td59_green'] as $c) {
        if (!in_array($c, $cols, true)) $pdo->exec("ALTER TABLE pr_employees ADD COLUMN $c REAL NOT NULL DEFAULT 0");
    }
    if ($from === 1) {
        // Version 1 seeded 2026 with the 2025 SI ceiling as a placeholder. Correct it
        // unless the user has already confirmed or changed the figure.
        $row = $pdo->query('SELECT params_json FROM pr_years WHERE year = 2026')->fetchColumn();
        if ($row) {
            $p = json_decode($row, true) ?: [];
            if ((float)($p['si_monthly_ceiling'] ?? 0) === 5551.0 && in_array('si_monthly_ceiling', $p['verify'] ?? [], true)) {
                $p['si_monthly_ceiling'] = 5742.00;
                $p['verify'] = array_values(array_diff($p['verify'], ['si_monthly_ceiling']));
            }
            $p += array_intersect_key(defaultPayrollParams(2026), array_flip(['child_deduction', 'housing_deduction_cap', 'green_deduction_cap']));
            $pdo->prepare('UPDATE pr_years SET params_json = ? WHERE year = 2026')->execute([json_encode($p)]);
        }
    }
    if ($from >= 1 && $from < 3) {
        // Versions 1-2 had no 3% super-reduced rate (books, newspapers and similar)
        $has = $pdo->prepare('SELECT COUNT(*) FROM acc_tax_codes WHERE code = ?');
        $add = $pdo->prepare("INSERT INTO acc_tax_codes (code, name, rate, direction, vat_type, sort_order)
                              SELECT ?, ?, 3, ?, 'standard', COALESCE((SELECT sort_order FROM acc_tax_codes WHERE code = ?), 0)");
        foreach ([['S3', 'Super-reduced rate 3%', 'sales', 'S5'], ['P3', 'Purchases 3%', 'purchases', 'P5']] as [$code, $name, $dir, $after]) {
            $has->execute([$code]);
            if (!(int)$has->fetchColumn()) $add->execute([$code, $name, $dir, $after]);
        }
    }
}

/** A Cyprus SME chart of accounts. system_key marks accounts used by automatic postings. */
function seedChartOfAccounts(PDO $pdo): void
{
    if ((int)$pdo->query('SELECT COUNT(*) FROM acc_accounts')->fetchColumn() > 0) return;

    // [code, name, type, subtype, system_key, is_bank, default_tax_code]
    $rows = [
        ['1000', 'Bank – Current Account',               'asset', 'bank', null, 1, ''],
        ['1010', 'Bank – Savings Account',               'asset', 'bank', null, 1, ''],
        ['1050', 'Petty Cash',                           'asset', 'bank', null, 1, ''],
        ['1100', 'Trade Debtors (Accounts Receivable)',  'asset', 'receivable', 'AR', 0, ''],
        ['1150', 'Other Debtors & Prepayments',          'asset', 'current_asset', null, 0, ''],
        ['1200', 'Inventory',                            'asset', 'inventory', null, 0, ''],
        ['1300', 'Staff Loans & Advances',               'asset', 'current_asset', null, 0, ''],
        ['1400', 'VAT Input (Recoverable)',              'asset', 'current_asset', 'VAT_IN', 0, ''],
        ['1500', 'Office Equipment',                     'asset', 'fixed_asset', null, 0, 'P19'],
        ['1505', 'Acc. Depreciation – Office Equipment', 'asset', 'fixed_asset', null, 0, ''],
        ['1520', 'Motor Vehicles',                       'asset', 'fixed_asset', null, 0, 'P19'],
        ['1525', 'Acc. Depreciation – Motor Vehicles',   'asset', 'fixed_asset', null, 0, ''],
        ['1540', 'Furniture & Fittings',                 'asset', 'fixed_asset', null, 0, 'P19'],
        ['1545', 'Acc. Depreciation – Furniture',        'asset', 'fixed_asset', null, 0, ''],
        ['1560', 'Computer Hardware & Software',         'asset', 'fixed_asset', null, 0, 'P19'],
        ['1565', 'Acc. Depreciation – Computers',        'asset', 'fixed_asset', null, 0, ''],
        ['1700', 'Deposits & Guarantees',                'asset', 'fixed_asset', null, 0, ''],

        ['2100', 'Trade Creditors (Accounts Payable)',   'liability', 'payable', 'AP', 0, ''],
        ['2150', 'Accruals & Other Creditors',           'liability', 'current_liability', null, 0, ''],
        ['2200', 'Net Salaries Payable',                 'liability', 'current_liability', 'PAY_NET', 0, ''],
        ['2210', 'Social Insurance & Funds Payable',     'liability', 'current_liability', 'PAY_SI', 0, ''],
        ['2220', 'GESY Contributions Payable',           'liability', 'current_liability', 'PAY_GESY', 0, ''],
        ['2230', 'PAYE Income Tax Payable',              'liability', 'current_liability', 'PAY_TAX', 0, ''],
        ['2240', 'Provident Fund Payable',               'liability', 'current_liability', 'PAY_PF', 0, ''],
        ['2250', 'Other Payroll Deductions Payable',     'liability', 'current_liability', 'PAY_OTHER', 0, ''],
        ['2300', 'VAT Output (Payable)',                 'liability', 'current_liability', 'VAT_OUT', 0, ''],
        ['2310', 'VAT Control – Tax Department',         'liability', 'current_liability', 'VAT_CONTROL', 0, ''],
        ['2400', 'Corporation Tax Payable',              'liability', 'current_liability', null, 0, ''],
        ['2450', 'Special Defence Contribution Payable', 'liability', 'current_liability', null, 0, ''],
        ['2500', "Directors' Current Accounts",          'liability', 'current_liability', null, 0, ''],
        ['2700', 'Customer Deposits & Advances',         'liability', 'current_liability', null, 0, ''],
        ['2800', 'Bank Loans',                           'liability', 'long_term_liability', null, 0, ''],

        ['3000', 'Share Capital',                        'equity', 'equity', null, 0, ''],
        ['3100', 'Share Premium',                        'equity', 'equity', null, 0, ''],
        ['3200', 'Retained Earnings',                    'equity', 'retained_earnings', 'RETAINED', 0, ''],
        ['3300', 'Dividends Paid',                       'equity', 'equity', null, 0, ''],
        ['3900', 'Opening Balance Equity',               'equity', 'equity', 'OPENING', 0, ''],

        ['4000', 'Sales – Goods',                        'income', 'revenue', null, 0, 'S19'],
        ['4010', 'Sales – Services',                     'income', 'revenue', null, 0, 'S19'],
        ['4100', 'Other Operating Income',               'income', 'other_income', null, 0, 'S19'],
        ['4200', 'Interest Income',                      'income', 'other_income', null, 0, 'EXS'],
        ['4300', 'Foreign Exchange Gains',               'income', 'other_income', null, 0, 'NVS'],
        ['4500', 'Discounts Received',                   'income', 'other_income', null, 0, 'NVS'],

        ['5000', 'Purchases – Goods for Resale',         'expense', 'cost_of_sales', null, 0, 'P19'],
        ['5100', 'Subcontractors & Direct Costs',        'expense', 'cost_of_sales', null, 0, 'P19'],
        ['5200', 'Carriage & Freight In',                'expense', 'cost_of_sales', null, 0, 'P19'],

        ['6000', 'Rent',                                 'expense', 'expense', null, 0, 'P19'],
        ['6010', 'Electricity & Water',                  'expense', 'expense', null, 0, 'P19'],
        ['6020', 'Telephone & Internet',                 'expense', 'expense', null, 0, 'P19'],
        ['6030', 'Office Supplies & Stationery',         'expense', 'expense', null, 0, 'P19'],
        ['6040', 'Repairs & Maintenance',                'expense', 'expense', null, 0, 'P19'],
        ['6050', 'Insurance',                            'expense', 'expense', null, 0, 'PZ'],
        ['6060', 'Motor Vehicle Expenses & Fuel',        'expense', 'expense', null, 0, 'P19'],
        ['6070', 'Travel & Accommodation',               'expense', 'expense', null, 0, 'P19'],
        ['6080', 'Meals & Entertainment',                'expense', 'expense', null, 0, 'P19'],
        ['6090', 'Advertising & Marketing',              'expense', 'expense', null, 0, 'P19'],
        ['6100', 'Accounting & Audit Fees',              'expense', 'expense', null, 0, 'P19'],
        ['6110', 'Legal & Professional Fees',            'expense', 'expense', null, 0, 'P19'],
        ['6120', 'Bank Charges & Commissions',           'expense', 'expense', null, 0, 'NVP'],
        ['6130', 'Software & Subscriptions',             'expense', 'expense', null, 0, 'P19'],
        ['6140', 'Postage & Courier',                    'expense', 'expense', null, 0, 'P19'],
        ['6150', 'Training & Seminars',                  'expense', 'expense', null, 0, 'P19'],
        ['6160', 'Municipal Taxes & Licences',           'expense', 'expense', null, 0, 'NVP'],
        ['6170', 'Registrar of Companies Fees',          'expense', 'expense', null, 0, 'NVP'],
        ['6180', 'Depreciation',                         'expense', 'expense', null, 0, 'NVP'],
        ['6190', 'Bad Debts',                            'expense', 'expense', null, 0, 'NVP'],
        ['6900', 'Sundry Expenses',                      'expense', 'expense', null, 0, 'P19'],

        ['7000', 'Gross Salaries & Wages',               'expense', 'payroll', 'PAY_GROSS', 0, 'NVP'],
        ['7010', 'Employer Social Insurance & Funds',    'expense', 'payroll', 'PAY_ER_SI', 0, 'NVP'],
        ['7020', 'Employer GESY Contributions',          'expense', 'payroll', 'PAY_ER_GESY', 0, 'NVP'],
        ['7030', 'Social Cohesion Fund',                 'expense', 'payroll', 'PAY_ER_SCF', 0, 'NVP'],
        ['7040', 'Employer Provident Fund',              'expense', 'payroll', 'PAY_ER_PF', 0, 'NVP'],
        ['7050', 'Staff Expense Reimbursements',         'expense', 'payroll', 'PAY_REIMB', 0, 'NVP'],
        ['7060', "Directors' Fees",                      'expense', 'payroll', null, 0, 'NVP'],

        ['8000', 'Interest Expense',                     'expense', 'finance', null, 0, 'NVP'],
        ['8100', 'Foreign Exchange Losses',              'expense', 'finance', null, 0, 'NVP'],
        ['8900', 'Corporation Tax',                      'expense', 'tax', null, 0, 'NVP'],
    ];

    $st = $pdo->prepare('INSERT INTO acc_accounts (code, name, type, subtype, system_key, is_bank, default_tax_code) VALUES (?,?,?,?,?,?,?)');
    foreach ($rows as $r) $st->execute($r);
}

/** Cyprus VAT codes. vat_type drives the VAT 4 box mapping in AccountingReports::vatReturn(). */
function seedTaxCodes(PDO $pdo): void
{
    if ((int)$pdo->query('SELECT COUNT(*) FROM acc_tax_codes')->fetchColumn() > 0) return;

    $rows = [
        ['S19', 'Standard rate 19%',                      19, 'sales', 'standard'],
        ['S9',  'Reduced rate 9%',                         9, 'sales', 'standard'],
        ['S5',  'Reduced rate 5%',                         5, 'sales', 'standard'],
        ['S3',  'Super-reduced rate 3%',                   3, 'sales', 'standard'],
        ['Z0',  'Zero-rated 0%',                           0, 'sales', 'zero'],
        ['EXP', 'Export outside the EU 0%',                0, 'sales', 'export'],
        ['EUG', 'EU supply of goods 0%',                   0, 'sales', 'eu_goods'],
        ['EUS', 'EU supply of services (reverse charge)',  0, 'sales', 'eu_services'],
        ['EXS', 'Exempt supply',                           0, 'sales', 'exempt'],
        ['NVS', 'No VAT / outside the scope',              0, 'sales', 'no_vat'],
        ['P19', 'Purchases 19%',                          19, 'purchases', 'standard'],
        ['P9',  'Purchases 9%',                            9, 'purchases', 'standard'],
        ['P5',  'Purchases 5%',                            5, 'purchases', 'standard'],
        ['P3',  'Purchases 3%',                            3, 'purchases', 'standard'],
        ['PZ',  'Zero-rated / exempt purchases',           0, 'purchases', 'zero'],
        ['RCG', 'EU acquisition of goods (reverse charge 19%)', 19, 'purchases', 'rc_eu_goods'],
        ['RCS', 'Services from abroad (reverse charge 19%)',    19, 'purchases', 'rc_eu_services'],
        ['RCD', 'Domestic reverse charge 19%',            19, 'purchases', 'rc_domestic'],
        ['NVP', 'No VAT / outside the scope',              0, 'purchases', 'no_vat'],
    ];
    $st = $pdo->prepare('INSERT INTO acc_tax_codes (code, name, rate, direction, vat_type, sort_order) VALUES (?,?,?,?,?,?)');
    foreach ($rows as $i => $r) $st->execute([...$r, $i]);
}

/**
 * Statutory payroll parameters per tax year. Every value is editable in
 * Payroll Settings; `verify` lists the figures an administrator should
 * confirm against the official announcements before relying on them.
 */
function defaultPayrollParams(int $year): array
{
    $common = [
        'si_employee_pct'           => 8.8,
        'si_employer_pct'           => 8.8,
        // Maximum insurable earnings (monthly-paid employees), set each January by the SI Services
        'si_monthly_ceiling'        => match (true) { $year <= 2025 => 5551.00, $year === 2026 => 5742.00, default => 6084.00 },
        'gesy_employee_pct'         => 2.65,
        'gesy_employer_pct'         => 2.90,
        'gesy_annual_cap'           => 180000,
        'scf_employer_pct'          => 2.0,
        'redundancy_employer_pct'   => 1.2,
        'hrda_employer_pct'         => 0.5,
        'holiday_fund_employer_pct' => 8.0,
        'contrib_cap_pct'           => 20,
        'exemption_20_cap'          => 8550,
        'thirteenth_separate_si_ceiling' => true,
    ];
    if ($year <= 2025) {
        return $common + [
            'tax_bands' => [[19500, 0], [28000, 20], [36300, 25], [60000, 30], [null, 35]],
            'child_deduction' => [], 'housing_deduction_cap' => 0, 'green_deduction_cap' => 0,
            'verify'    => [],
        ];
    }
    return $common + [
        // Tax reform effective 1 January 2026
        'tax_bands' => [[22000, 0], [32000, 20], [42000, 25], [72000, 30], [null, 35]],
        // Deductions an employee can claim through PAYE on form T.D.59. Child amounts are for the
        // 1st, 2nd and 3rd-and-later child; they are only a helper, the declared amount is used.
        'child_deduction'       => [1000, 1250, 1500],
        'housing_deduction_cap' => 2000,
        'green_deduction_cap'   => 1000,
        'verify'    => [],
    ];
}

function seedPayrollYears(PDO $pdo): void
{
    $st = $pdo->prepare('INSERT OR IGNORE INTO pr_years (year, params_json) VALUES (?, ?)');
    foreach ([2025, 2026, 2027] as $y) $st->execute([$y, json_encode(defaultPayrollParams($y))]);
}

function seedBooksSettings(PDO $pdo): void
{
    $defaults = [
        'ACC_INVOICE_PREFIX'  => 'INV-',
        'ACC_CREDIT_PREFIX'   => 'CN-',
        'ACC_FY_START_MONTH'  => '1',
        'ACC_LOCK_DATE'       => '',
        'ACC_VAT_REGISTERED'  => '1',
        'ACC_VAT_NUMBER'      => '',
        'ACC_INVOICE_FOOTER'  => '',
        'MODULE_SAP'          => '1',
        'PAYROLL_HOLIDAY_FUND'=> '0',
        'PAYROLL_EMPLOYER_SI_NO' => '',
    ];
    $st = $pdo->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)');
    foreach ($defaults as $k => $v) $st->execute([$k, $v]);
}
