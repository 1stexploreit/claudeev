<?php
/**
 * Library — Issue / Return / Current Issued (tab-based)
 * Path: ems/software/module/library/issue.php
 */
require_once dirname(dirname(__DIR__)) . '/include/init.php';

const LIB_FINE_PER_DAY = 5;     // ৳5 per overdue day
const LIB_PER_PAGE     = 15;
const LIB_DEFAULT_LOAN = '+14 days';

$pageTitle  = lang('issue_return') ?: 'Issue / Return';
$activePage = 'library';
$extraJs    = ['module/library/js.php'];

$tab     = $_GET['tab'] ?? 'issue';
$search  = trim($_GET['search'] ?? '');
$statusF = $_GET['filter_status'] ?? '';
$page    = max(1, (int)($_GET['page'] ?? 1));

$todayStr   = date('Y-m-d');
$defaultDue = date('Y-m-d', strtotime(LIB_DEFAULT_LOAN));

// ── Table checks ──────────────────────────────────────────────────────────
$tableExists = static function (string $table): bool {
    try {
        fetchOne("SELECT 1 FROM {$table} LIMIT 1");
        return true;
    } catch (Exception $e) {
        return false;
    }
};
$bookTbl    = $tableExists('tbl_library_book');
$issueTbl   = $tableExists('tbl_library_issue');
$studentTbl = $tableExists('tbl_students');

// ── "Current Issued" tab data + stats ─────────────────────────────────────
$issuedData      = null;
$statTotalIssued = $statOverdue = $statDueToday = 0;
$statTotalFine   = 0.0;

if ($tab === 'issued') {
    if ($issueTbl) {
        $iWhere  = "WHERE i.client_id = ? AND i.status = 'Issued'";
        $iParams = [$clientId];

        if ($search !== '') {
            $iWhere .= " AND (b.title LIKE ? OR b.barcode LIKE ? OR s.student_name LIKE ? OR s.student_id LIKE ?)";
            $like = "%{$search}%";
            array_push($iParams, $like, $like, $like, $like);
        }
        if ($statusF === 'overdue') {
            $iWhere .= " AND i.due_date < CURDATE()";
        } elseif ($statusF === 'today') {
            $iWhere .= " AND i.due_date = CURDATE()";
        } elseif ($statusF === 'ontime') {
            $iWhere .= " AND i.due_date >= CURDATE()";
        }

        $issuedData = paginate(
            "SELECT i.*, b.title AS book_title, b.barcode, b.author,
                    s.student_name, s.student_id AS student_code, s.class_section_id,
                    cs.class_name, cs.section_name,
                    DATEDIFF(CURDATE(), i.due_date) AS overdue_days
             FROM tbl_library_issue i
             LEFT JOIN tbl_library_book b ON b.id = i.book_id
             LEFT JOIN tbl_students s ON s.id = i.student_id
             LEFT JOIN tbl_class_section cs ON cs.id = s.class_section_id
             {$iWhere}
             ORDER BY i.due_date ASC",
            $iParams, $page, LIB_PER_PAGE
        );

        // One conditional-aggregate query for all four header stats.
        $stats = fetchOne(
            "SELECT
                COUNT(*) AS total,
                COALESCE(SUM(due_date < CURDATE()), 0) AS overdue,
                COALESCE(SUM(due_date = CURDATE()), 0) AS due_today,
                COALESCE(SUM(GREATEST(DATEDIFF(CURDATE(), due_date), 0) * ?), 0) AS total_fine
             FROM tbl_library_issue
             WHERE client_id = ? AND status = 'Issued'",
            [LIB_FINE_PER_DAY, $clientId]
        ) ?: [];

        $statTotalIssued = (int)   ($stats['total']      ?? 0);
        $statOverdue     = (int)   ($stats['overdue']    ?? 0);
        $statDueToday    = (int)   ($stats['due_today']  ?? 0);
        $statTotalFine   = (float) ($stats['total_fine'] ?? 0);
    } else {
        // Fallback shape so the view renders cleanly without the table.
        $issuedData = ['data'=>[],'total'=>0,'page'=>1,'perPage'=>LIB_PER_PAGE,'totalPages'=>1,'hasNext'=>false,'hasPrev'=>false];
    }
}

// ── Today's summary + badge count (single query) ──────────────────────────
$todayIssued = $todayReturned = $badgeCount = 0;
if ($issueTbl) {
    $summary = fetchOne(
        "SELECT
            COALESCE(SUM(issue_date = CURDATE()), 0) AS issued_today,
            COALESCE(SUM(return_date = CURDATE() AND status = 'Returned'), 0) AS returned_today,
            COALESCE(SUM(status = 'Issued'), 0) AS currently_issued
         FROM tbl_library_issue
         WHERE client_id = ?",
        [$clientId]
    ) ?: [];

    $todayIssued   = (int) ($summary['issued_today']     ?? 0);
    $todayReturned = (int) ($summary['returned_today']   ?? 0);
    $badgeCount    = (int) ($summary['currently_issued'] ?? 0);
}

/**
 * Render the shared "Step 1 — Select Student" block for a tab.
 *
 * @param string $p   id prefix, e.g. 'iss' or 'ret'
 * @param string $fn  JS function infix, e.g. 'Issue' or 'Return'
 */
function renderStudentSelect(string $p, string $fn, string $searchPlaceholder): void
{
    $scan   = lang('scan_mode') ?: 'Scan';
    $srch   = lang('search_mode') ?: 'Search';
    ?>
    <div class="ir-step">
        <div class="ir-step-header">
            <h3><span class="step-num" style="background:#7c3aed;">1</span> <?= lang('select_student') ?: 'Select Student' ?></h3>
            <div class="mode-btns">
                <button class="mode-btn active" id="<?= $p ?>ModeQR" onclick="set<?= $fn ?>StudentMode('qr')">📷 <?= $scan ?></button>
                <button class="mode-btn" id="<?= $p ?>ModeSearch" onclick="set<?= $fn ?>StudentMode('search')">🔍 <?= $srch ?></button>
            </div>
        </div>
        <div class="scan-input" id="<?= $p ?>QRPanel">
            <input type="text" id="<?= $p ?>StudentQR" class="form-input scan-purple"
                   placeholder="<?= lang('scan_student_id') ?: 'Scan Student ID Card...' ?>"
                   onkeyup="on<?= $fn ?>StudentScan(event)" />
        </div>
        <div class="scan-input" id="<?= $p ?>SearchPanel" style="display:none;">
            <input type="text" id="<?= $p ?>StudentSearch" class="form-input"
                   placeholder="<?= e($searchPlaceholder) ?>" oninput="search<?= $fn ?>Students()" />
            <div id="<?= $p ?>StudentResults" style="max-height:120px;overflow-y:auto;margin-top:6px;"></div>
        </div>
        <div class="selected-banner green" id="<?= $p ?>SelectedStudent" style="display:none;">
            <div style="display:flex;align-items:center;gap:10px;">
                <div class="sel-avatar" style="background:#16a34a;" id="<?= $p ?>SelInitial">S</div>
                <div>
                    <div style="font-weight:700;color:#111827;" id="<?= $p ?>SelName"></div>
                    <div style="font-size:0.75rem;color:#6b7280;" id="<?= $p ?>SelInfo"></div>
                </div>
            </div>
            <button style="padding:6px;border:none;background:none;cursor:pointer;color:#dc2626;" onclick="clear<?= $fn ?>Student()">
                <i data-feather="x" style="width:16px;height:16px;"></i>
            </button>
        </div>
    </div>
    <?php
}

require_once SOFTWARE_PATH . 'include/header.php';
require_once SOFTWARE_PATH . 'include/sidebar.php';
require_once SOFTWARE_PATH . 'include/topbar.php';
?>

<style>
.lib-wrap { width:100%; }
.lib-card { background:#fff; border-radius:var(--radius); border:1px solid #e5e7eb; box-shadow:var(--card-shadow); }
.lib-nav { display:flex; gap:8px; padding:16px 24px; border-bottom:1px solid #f3f4f6; flex-wrap:wrap; align-items:center; }
.lib-nav-tab { padding:8px 16px; border-radius:8px; font-size:0.85rem; font-weight:600; border:1px solid #d1d5db; background:#fff; color:#374151; cursor:pointer; display:inline-flex; align-items:center; gap:6px; text-decoration:none; transition:all 150ms; }
.lib-nav-tab:hover { border-color:var(--primary); color:var(--primary); }
.lib-nav-tab.active { background:var(--primary); color:#fff; border-color:var(--primary); }
.lib-nav-tab .cnt { font-size:0.7rem; padding:1px 6px; border-radius:999px; font-weight:700; }
.lib-nav-tab.active .cnt { background:rgba(255,255,255,0.25); }
.lib-nav-tab:not(.active) .cnt { background:#fef3c7; color:#a16207; }
.nav-sep { width:1px; height:28px; background:#d1d5db; }
.tab-content { display:none; }
.tab-content.active { display:block; }

/* Issue/Return layout */
.ir-grid { display:grid; grid-template-columns:2fr 1fr; gap:16px; padding:20px 24px; }
.ir-step { background:#fff; border:1px solid #e5e7eb; border-radius:var(--radius); overflow:hidden; }
.ir-step-header { padding:12px 16px; border-bottom:1px solid #f3f4f6; display:flex; align-items:center; justify-content:space-between; }
.ir-step-header h3 { font-weight:700; color:#111827; font-size:0.9rem; display:flex; align-items:center; gap:8px; margin:0; }
.step-num { width:24px; height:24px; border-radius:50%; display:flex; align-items:center; justify-content:center; font-size:0.7rem; font-weight:700; color:#fff; flex-shrink:0; }
.mode-btns { display:flex; gap:4px; }
.mode-btn { padding:4px 10px; border-radius:6px; font-size:0.75rem; font-weight:600; border:1px solid #d1d5db; background:#fff; color:#374151; cursor:pointer; transition:all 150ms; }
.mode-btn.active { background:var(--primary); color:#fff; border-color:var(--primary); }

/* Scan input */
.scan-input { padding:12px 16px; }
.scan-input input { width:100%; padding:10px 14px; text-align:center; font-family:monospace; font-size:1rem; letter-spacing:1px; border-radius:8px; }
.scan-purple { border:2px solid #a855f7; background:#faf5ff; }
.scan-purple:focus { border-color:#7c3aed; outline:none; }
.scan-blue { border:2px solid #3b82f6; background:#eff6ff; }
.scan-blue:focus { border-color:#2563eb; outline:none; }

/* Selected student banner */
.selected-banner { padding:12px 16px; border-top:1px solid #f3f4f6; display:flex; align-items:center; justify-content:space-between; }
.selected-banner.green { background:#f0fdf4; }
.sel-avatar { width:38px; height:38px; border-radius:50%; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:0.9rem; flex-shrink:0; color:#fff; }

/* Book items in issue list */
.issue-book-item { display:flex; align-items:center; justify-content:space-between; padding:8px 12px; border-radius:8px; margin-bottom:6px; }
.issue-book-item.green { background:#f0fdf4; border:1px solid #bbf7d0; }

/* Search results */
.search-result { padding:8px 12px; border-radius:8px; border:1px solid #e5e7eb; background:#f9fafb; cursor:pointer; margin-bottom:4px; transition:all 150ms; }
.search-result:hover { background:#e0f2fe; border-color:var(--primary); }

/* Action panel */
.action-panel { border:2px solid; border-radius:var(--radius); overflow:hidden; }
.action-panel.issue { border-color:#22c55e; }
.action-panel.ret { border-color:#3b82f6; }
.action-panel-header { padding:14px 16px; border-bottom:1px solid; }
.action-panel-header.issue { background:#f0fdf4; border-color:#bbf7d0; }
.action-panel-header.ret { background:#eff6ff; border-color:#bfdbfe; }
.action-panel-body { padding:16px; }
.big-action-btn { width:100%; padding:14px; border-radius:10px; font-weight:700; font-size:1rem; border:none; color:#fff; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:8px; transition:all 150ms; }
.big-action-btn:disabled { opacity:0.5; cursor:not-allowed; }
.big-action-btn.green { background:#16a34a; } .big-action-btn.green:hover:not(:disabled) { background:#15803d; }
.big-action-btn.blue { background:#2563eb; } .big-action-btn.blue:hover:not(:disabled) { background:#1d4ed8; }

/* Summary box */
.summary-box { border:1px solid #e5e7eb; border-radius:var(--radius); padding:16px; margin-top:12px; }
.summary-grid { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
.sum-item { text-align:center; padding:10px; border-radius:8px; }
.sum-item .sv { font-size:1.4rem; font-weight:800; }
.sum-item .sl { font-size:0.7rem; color:#6b7280; margin-top:2px; }

/* Return book checkboxes */
.return-book-item { padding:10px 14px; border-radius:10px; border:2px solid #e5e7eb; cursor:pointer; margin-bottom:6px; transition:all 150ms; }
.return-book-item:hover { border-color:#93c5fd; }
.return-book-item.selected { border-color:#3b82f6; background:#eff6ff; }

/* Fine box */
.fine-box { padding:10px 14px; border-radius:8px; background:#fef2f2; border:1px solid #fecaca; display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; }

/* Issued table extras */
.code-cell { font-family:monospace; font-weight:700; color:var(--primary); font-size:0.85rem; }
.status-badge { padding:2px 10px; border-radius:999px; font-size:0.7rem; font-weight:700; display:inline-block; }
.st-overdue { background:#fee2e2; color:#dc2626; } .st-due { background:#fef3c7; color:#a16207; } .st-ok { background:#dcfce7; color:#15803d; }
.lib-stats { display:grid; grid-template-columns:repeat(4,1fr); gap:12px; padding:16px 24px; border-bottom:1px solid #f3f4f6; background:#fafafa; }
.ls-box { padding:12px; border-radius:8px; border:1px solid #e5e7eb; background:#fff; text-align:center; }
.ls-box .ls-val { font-size:1.3rem; font-weight:800; }
.ls-box .ls-lbl { font-size:0.7rem; font-weight:600; color:#6b7280; margin-top:2px; }
.lib-toolbar { padding:14px 24px; border-bottom:1px solid #f3f4f6; display:flex; align-items:center; flex-wrap:wrap; gap:10px; }
.lib-search { flex:1; min-width:200px; position:relative; }
.lib-search input { width:100%; padding:8px 12px 8px 36px; }
.lib-search .s-icon { position:absolute; left:10px; top:50%; transform:translateY(-50%); color:#9ca3af; pointer-events:none; }
.actions { display:flex; gap:4px; justify-content:flex-end; }
.act-btn { width:32px; height:32px; display:inline-flex; align-items:center; justify-content:center; border-radius:6px; border:none; background:transparent; color:#6b7280; cursor:pointer; transition:all 150ms; }
.act-btn:hover { background:#f3f4f6; color:#111827; }
.empty-state { text-align:center; padding:56px 20px; color:#9ca3af; }
.pagi-wrap { padding:14px 24px; border-top:1px solid #f3f4f6; }
.days-over { color:#dc2626; } .days-left { color:#16a34a; }

@media (max-width:768px) { .ir-grid { grid-template-columns:1fr; } .lib-stats { grid-template-columns:repeat(2,1fr); } }
@media (max-width:640px) { .lib-nav { padding:12px 16px; } .ir-grid { padding:12px 16px; } .lib-toolbar { padding:12px 16px; } .hide-sm { display:none; } }
</style>

<div class="lib-wrap">
<div class="lib-card">

    <!-- Page nav -->
    <div class="lib-nav">
        <a href="<?= BASE_URL ?>software/module/library/" class="lib-nav-tab">
            <i data-feather="book" style="width:15px;height:15px;"></i> <?= lang('book_inventory') ?: 'Books' ?>
        </a>
        <span class="nav-sep"></span>
        <a href="?tab=issue" class="lib-nav-tab <?= $tab === 'issue' ? 'active' : '' ?>">
            <i data-feather="plus-circle" style="width:15px;height:15px;"></i> <?= lang('issue_book') ?: 'Issue Book' ?>
        </a>
        <a href="?tab=return" class="lib-nav-tab <?= $tab === 'return' ? 'active' : '' ?>">
            <i data-feather="check-circle" style="width:15px;height:15px;"></i> <?= lang('return_book') ?: 'Return Book' ?>
        </a>
        <a href="?tab=issued" class="lib-nav-tab <?= $tab === 'issued' ? 'active' : '' ?>">
            <i data-feather="clipboard" style="width:15px;height:15px;"></i> <?= lang('current_issued') ?: 'Current Issued' ?>
            <span class="cnt"><?= $badgeCount ?></span>
        </a>
    </div>

    <!-- ═══════════════════════════════════════════════════════════════ -->
    <!-- TAB: ISSUE BOOK                                                 -->
    <!-- ═══════════════════════════════════════════════════════════════ -->
    <div class="tab-content <?= $tab === 'issue' ? 'active' : '' ?>">
        <div class="ir-grid">
            <!-- Left column -->
            <div style="display:flex;flex-direction:column;gap:14px;">

                <!-- Step 1: Select Student -->
                <?php renderStudentSelect('iss', 'Issue', (lang('search') ?: 'Search') . ' ' . (lang('student_name') ?: 'name') . ', ID...'); ?>

                <!-- Step 2: Scan Books (shown after student selected) -->
                <div class="ir-step" id="issBookScanStep" style="display:none;">
                    <div class="ir-step-header">
                        <h3><span class="step-num" style="background:#2563eb;">2</span> <?= lang('scan_books') ?: 'Scan Books' ?></h3>
                        <div class="mode-btns">
                            <button class="mode-btn active" id="issBookModeQR" onclick="setIssueBookMode('qr')">📷 <?= lang('scan_mode') ?: 'Scan' ?></button>
                            <button class="mode-btn" id="issBookModeSearch" onclick="setIssueBookMode('search')">🔍 <?= lang('search_mode') ?: 'Search' ?></button>
                        </div>
                    </div>
                    <div class="scan-input" id="issBookQRPanel">
                        <input type="text" id="issBookQR" class="form-input scan-blue" placeholder="<?= lang('scan_book_barcode') ?: 'Scan Book Barcode...' ?>" onkeyup="onIssueBookScan(event)" />
                        <p style="font-size:0.7rem;color:#9ca3af;text-align:center;margin-top:4px;"><?= lang('scan_books') ?: 'Scan books one by one' ?></p>
                    </div>
                    <div class="scan-input" id="issBookSearchPanel" style="display:none;">
                        <input type="text" id="issBookSearch" class="form-input" placeholder="<?= lang('search') ?: 'Search' ?> <?= lang('title') ?: 'title' ?>, <?= lang('author') ?: 'author' ?>, <?= lang('barcode') ?: 'barcode' ?>..." oninput="searchIssueBooks()" />
                        <div id="issBookResults" style="max-height:120px;overflow-y:auto;margin-top:6px;"></div>
                    </div>
                </div>

                <!-- Books to Issue List -->
                <div class="ir-step" id="issBooksListStep" style="display:none;">
                    <div class="ir-step-header">
                        <h3><i data-feather="check-square" style="width:16px;height:16px;color:#16a34a;"></i> <?= lang('books_to_issue') ?: 'Books to Issue' ?></h3>
                        <span class="badge badge-success" id="issBooksCount">0</span>
                    </div>
                    <div style="padding:10px 16px;max-height:180px;overflow-y:auto;" id="issBooksListBody"></div>
                    <div id="issNoBooksMsg" style="padding:16px;text-align:center;color:#9ca3af;font-size:0.85rem;">
                        <?= lang('scan_books') ?: 'Scan books to add them here' ?>
                    </div>
                </div>

                <!-- Student's currently issued books -->
                <div class="ir-step" id="issCurrentBooksStep" style="display:none;">
                    <div class="ir-step-header" style="background:#fffbeb;">
                        <h3 style="color:#a16207;font-size:0.85rem;">
                            <i data-feather="clock" style="width:14px;height:14px;"></i>
                            <?= lang('already_issued') ?: 'Already Issued (Not Returned)' ?>
                        </h3>
                        <span class="badge badge-warning" id="issCurrentCount">0</span>
                    </div>
                    <div style="max-height:140px;overflow-y:auto;" id="issCurrentBooksBody"></div>
                </div>
            </div>

            <!-- Right column — Action panel -->
            <div style="display:flex;flex-direction:column;gap:14px;">
                <div class="action-panel issue">
                    <div class="action-panel-header issue">
                        <h3 style="font-weight:700;color:#15803d;font-size:1rem;">📤 <?= lang('issue_settings') ?: 'Issue Settings' ?></h3>
                    </div>
                    <div class="action-panel-body">
                        <div class="field" style="margin-bottom:12px;">
                            <label style="font-size:0.8rem;font-weight:600;color:#374151;display:block;margin-bottom:4px;"><?= lang('issue_date') ?: 'Issue Date' ?></label>
                            <input type="date" id="issDate" class="form-input" value="<?= $todayStr ?>" />
                        </div>
                        <div class="field" style="margin-bottom:12px;">
                            <label style="font-size:0.8rem;font-weight:600;color:#374151;display:block;margin-bottom:4px;"><?= lang('due_date') ?: 'Due Date' ?></label>
                            <input type="date" id="issDueDate" class="form-input" value="<?= $defaultDue ?>" />
                        </div>
                        <div class="field" style="margin-bottom:16px;">
                            <label style="font-size:0.8rem;font-weight:600;color:#374151;display:block;margin-bottom:4px;"><?= lang('issue_remarks') ?: 'Remarks' ?></label>
                            <textarea id="issRemarks" class="form-input" rows="2" placeholder="<?= lang('issue_remarks') ?: 'Optional notes...' ?>"></textarea>
                        </div>
                        <button class="big-action-btn green" id="issConfirmBtn" disabled onclick="confirmIssueAll()">
                            <i data-feather="check" style="width:20px;height:20px;"></i>
                            <?= lang('issue_all_books') ?: 'ISSUE ALL BOOKS' ?>
                        </button>
                    </div>
                </div>

                <div class="summary-box">
                    <h4 style="font-weight:700;color:#374151;font-size:0.85rem;margin-bottom:10px;"><?= lang('todays_summary') ?: "Today's Summary" ?></h4>
                    <div class="summary-grid">
                        <div class="sum-item" style="background:#f0fdf4;border-radius:8px;">
                            <div class="sv" style="color:#16a34a;" id="summaryIssued"><?= $todayIssued ?></div>
                            <div class="sl"><?= lang('issued_count') ?: 'Issued' ?></div>
                        </div>
                        <div class="sum-item" style="background:#eff6ff;border-radius:8px;">
                            <div class="sv" style="color:#2563eb;" id="summaryReturned"><?= $todayReturned ?></div>
                            <div class="sl"><?= lang('return_book') ?: 'Returned' ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══════════════════════════════════════════════════════════════ -->
    <!-- TAB: RETURN BOOK                                                -->
    <!-- ═══════════════════════════════════════════════════════════════ -->
    <div class="tab-content <?= $tab === 'return' ? 'active' : '' ?>">
        <div class="ir-grid">
            <div style="display:flex;flex-direction:column;gap:14px;">

                <!-- Step 1: Select Student -->
                <?php renderStudentSelect('ret', 'Return', (lang('search') ?: 'Search') . '...'); ?>

                <!-- Step 2: Select books to return -->
                <div class="ir-step" id="retBooksStep" style="display:none;">
                    <div class="ir-step-header">
                        <h3><span class="step-num" style="background:#2563eb;">2</span> <?= lang('select_books_to_return') ?: 'Select Books to Return' ?></h3>
                        <span class="badge badge-info" id="retBooksCount">0</span>
                    </div>
                    <div style="padding:10px 16px;max-height:280px;overflow-y:auto;" id="retBooksListBody"></div>
                    <div id="retNoBooksMsg" style="display:none;padding:16px;text-align:center;color:#9ca3af;font-size:0.85rem;">
                        <?= lang('no_books_issued_student') ?: 'No books currently issued to this student' ?>
                    </div>
                </div>
            </div>

            <!-- Right column — Return action -->
            <div>
                <div class="action-panel ret">
                    <div class="action-panel-header ret">
                        <h3 style="font-weight:700;color:#1d4ed8;font-size:1rem;">📥 <?= lang('return_settings') ?: 'Return Settings' ?></h3>
                    </div>
                    <div class="action-panel-body">
                        <div class="field" style="margin-bottom:12px;">
                            <label style="font-size:0.8rem;font-weight:600;color:#374151;display:block;margin-bottom:4px;"><?= lang('return_date') ?: 'Return Date' ?></label>
                            <input type="date" id="retDate" class="form-input" value="<?= $todayStr ?>" />
                        </div>
                        <div class="field" style="margin-bottom:12px;">
                            <label style="font-size:0.8rem;font-weight:600;color:#374151;display:block;margin-bottom:4px;"><?= lang('return_condition') ?: 'Condition' ?></label>
                            <select id="retCondition" class="form-input">
                                <option value="Good"><?= lang('good') ?: 'Good' ?></option>
                                <option value="Damaged"><?= lang('damaged') ?: 'Damaged' ?></option>
                                <option value="Lost"><?= lang('lost') ?: 'Lost' ?></option>
                            </select>
                        </div>
                        <div class="fine-box" id="retFineBox" style="display:none;">
                            <span style="font-size:0.85rem;color:#374151;"><?= lang('total_fine') ?: 'Total Fine' ?>:</span>
                            <span style="font-size:1.1rem;font-weight:800;color:#dc2626;" id="retFineAmount">৳0</span>
                        </div>
                        <button class="big-action-btn blue" id="retConfirmBtn" disabled onclick="confirmReturnSelected()">
                            <i data-feather="check" style="width:20px;height:20px;"></i>
                            <?= lang('return_selected') ?: 'RETURN SELECTED' ?>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══════════════════════════════════════════════════════════════ -->
    <!-- TAB: CURRENT ISSUED                                             -->
    <!-- ═══════════════════════════════════════════════════════════════ -->
    <div class="tab-content <?= $tab === 'issued' ? 'active' : '' ?>">

        <!-- Stats -->
        <div class="lib-stats">
            <div class="ls-box"><div class="ls-val" style="color:#2563eb;"><?= number_format($statTotalIssued) ?></div><div class="ls-lbl"><?= lang('issued_count') ?: 'Total Issued' ?></div></div>
            <div class="ls-box"><div class="ls-val" style="color:#dc2626;"><?= number_format($statOverdue) ?></div><div class="ls-lbl"><?= lang('overdue') ?: 'Overdue' ?></div></div>
            <div class="ls-box"><div class="ls-val" style="color:#d97706;"><?= number_format($statDueToday) ?></div><div class="ls-lbl"><?= lang('due_today') ?: 'Due Today' ?></div></div>
            <div class="ls-box"><div class="ls-val" style="color:#7c3aed;">৳<?= number_format($statTotalFine, 0) ?></div><div class="ls-lbl"><?= lang('total_fine') ?: 'Total Fine' ?></div></div>
        </div>

        <!-- Toolbar -->
        <div class="lib-toolbar">
            <div class="lib-search">
                <i data-feather="search" class="s-icon" style="width:16px;height:16px;"></i>
                <input type="text" class="form-input" value="<?= e($search) ?>" placeholder="<?= lang('search') ?: 'Search' ?>..."
                       onkeyup="debouncedIssuedSearch(this.value)" />
            </div>
            <select class="form-input" style="width:auto;min-width:140px;" onchange="applyIssuedFilter(this.value)">
                <option value=""><?= lang('all_status') ?: 'All Status' ?></option>
                <option value="overdue" <?= $statusF === 'overdue' ? 'selected' : '' ?>><?= lang('overdue_only') ?: 'Overdue Only' ?></option>
                <option value="today" <?= $statusF === 'today' ? 'selected' : '' ?>><?= lang('due_today') ?: 'Due Today' ?></option>
                <option value="ontime" <?= $statusF === 'ontime' ? 'selected' : '' ?>><?= lang('on_time') ?: 'On Time' ?></option>
            </select>
            <button class="btn btn-outline" onclick="exportIssued()">
                <i data-feather="download" style="width:16px;height:16px;margin-right:6px;"></i>
                <?= lang('export_csv') ?: 'Export' ?>
            </button>
        </div>

        <!-- Table -->
        <div style="overflow-x:auto;">
            <table class="table">
                <thead><tr>
                    <th style="width:40px;text-align:center;">#</th>
                    <th><?= lang('title') ?: 'Book' ?></th>
                    <th><?= lang('student') ?: 'Student' ?></th>
                    <th class="hide-sm"><?= lang('issue_date') ?: 'Issue Date' ?></th>
                    <th><?= lang('due_date') ?: 'Due Date' ?></th>
                    <th style="text-align:center;" class="hide-sm"><?= lang('days_left') ?: 'Days' ?></th>
                    <th style="text-align:center;"><?= lang('fine_amount') ?: 'Fine' ?></th>
                    <th style="text-align:center;"><?= lang('status') ?: 'Status' ?></th>
                    <th style="text-align:right;"><?= lang('actions') ?: 'Action' ?></th>
                </tr></thead>
                <tbody>
                    <?php if (!empty($issuedData['data'])): ?>
                        <?php $sl = (($issuedData['page'] - 1) * $issuedData['perPage']) + 1; ?>
                        <?php foreach ($issuedData['data'] as $iss): ?>
                            <?php
                            $overdueDays = (int) ($iss['overdue_days'] ?? 0);
                            $isOverdue   = $overdueDays > 0;
                            $isDueToday  = ($iss['due_date'] ?? null) === $todayStr;
                            $fine        = $isOverdue ? $overdueDays * LIB_FINE_PER_DAY : 0;
                            $rowBg       = $isOverdue ? 'background:#fef2f2;' : ($isDueToday ? 'background:#fffbeb;' : '');
                            ?>
                            <tr style="<?= $rowBg ?>">
                                <td style="text-align:center;"><?= $sl++ ?></td>
                                <td>
                                    <div style="font-weight:600;color:#111827;font-size:0.85rem;"><?= e($iss['book_title'] ?? '—') ?></div>
                                    <div style="font-size:0.7rem;color:#9ca3af;font-family:monospace;"><?= e($iss['barcode'] ?? '') ?></div>
                                </td>
                                <td>
                                    <div style="font-weight:600;font-size:0.85rem;"><?= e($iss['student_name'] ?? '—') ?></div>
                                    <div style="font-size:0.7rem;color:#9ca3af;"><?= e($iss['student_code'] ?? '') ?> · <?= e(trim(($iss['class_name'] ?? '') . ' ' . ($iss['section_name'] ?? ''))) ?></div>
                                </td>
                                <td class="hide-sm" style="font-size:0.85rem;color:#6b7280;"><?= e($iss['issue_date'] ?? '') ?></td>
                                <td style="font-size:0.85rem;font-weight:600;<?= $isOverdue ? 'color:#dc2626;' : '' ?>"><?= e($iss['due_date'] ?? '') ?></td>
                                <td class="hide-sm <?= $isOverdue ? 'days-over' : 'days-left' ?>" style="text-align:center;font-weight:700;font-size:0.85rem;">
                                    <?= $isOverdue ? $overdueDays . 'd over' : abs($overdueDays) . 'd left' ?>
                                </td>
                                <td style="text-align:center;font-weight:700;font-size:0.85rem;<?= $fine > 0 ? 'color:#dc2626;' : '' ?>">
                                    <?= $fine > 0 ? '৳' . number_format($fine) : '—' ?>
                                </td>
                                <td style="text-align:center;">
                                    <?php if ($isOverdue): ?>
                                        <span class="status-badge st-overdue"><?= lang('overdue') ?: 'Overdue' ?></span>
                                    <?php elseif ($isDueToday): ?>
                                        <span class="status-badge st-due"><?= lang('due_today') ?: 'Due Today' ?></span>
                                    <?php else: ?>
                                        <span class="status-badge st-ok"><?= lang('on_time') ?: 'On Time' ?></span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:right;">
                                    <a href="?tab=return&quick_return=<?= urlencode((string) ($iss['student_id'] ?? '')) ?>" class="btn btn-primary" style="font-size:0.75rem;padding:4px 10px;">
                                        <?= lang('quick_return') ?: 'Return' ?>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="9">
                            <div class="empty-state">
                                <i data-feather="clipboard" style="width:48px;height:48px;margin:0 auto 12px;display:block;opacity:0.3;"></i>
                                <p style="font-weight:600;color:#374151;"><?= lang('no_issued_books') ?: 'No books currently issued' ?></p>
                            </div>
                        </td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if (!empty($issuedData['data'])): ?>
        <div class="pagi-wrap"><?= paginationHtml($issuedData, 'issue', ['tab'=>'issued','search'=>$search,'filter_status'=>$statusF]) ?></div>
        <?php endif; ?>
    </div>

</div>
</div>

<?php require_once SOFTWARE_PATH . 'include/footer.php'; ?>
