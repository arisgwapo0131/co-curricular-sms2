<?php
// ============================================================
//  VOLUNTEER.PHP  (app/dashboard/)
//  Co-Curricular Management System — Volunteer Hours Module
//  Student Event Volunteering & Adviser Role Verification
// ============================================================
require_once __DIR__ . '/../shared/db.php';
require_once __DIR__ . '/../shared/security.php';
require_auth();

// Ensure DB schema and authentic seed opportunities exist
require_once __DIR__ . '/../shared/init_volunteer.php';
require_once __DIR__ . '/../shared/volunteer_helpers.php';

$sess_first   = htmlspecialchars($_SESSION['first_name'] ?? '');
$sess_last    = htmlspecialchars($_SESSION['last_name']  ?? '');
$sess_role    = $_SESSION['role'] ?? 'student';
$sess_initial = strtoupper(substr($_SESSION['first_name'] ?? 'U', 0, 1));
$sess_pic     = $_SESSION['profile_pic'] ?? null;
$user_id      = (int)$_SESSION['user_id'];

$ACTIVE_NAV   = 'volunteer';

// ── 1. STUDENT PROFILE & METRICS ──────────────────────────────────────
$student_info   = null;
$student_course = '';
$student_number = '';
$student_year   = '';

if ($sess_role === 'student') {
    $s_stmt = $conn->prepare("
        SELECT u.first_name, u.last_name, u.email, s.student_number, s.course, s.year_level, s.section
        FROM users u
        LEFT JOIN students s ON (s.user_id = u.id OR (s.first_name = u.first_name AND s.last_name = u.last_name))
        WHERE u.id = ? LIMIT 1
    ");
    if ($s_stmt) {
        $s_stmt->bind_param('i', $user_id);
        $s_stmt->execute();
        $student_info = $s_stmt->get_result()->fetch_assoc();
        $s_stmt->close();
    }
    $student_course = $student_info['course'] ?? 'Bachelor of Science in Information Technology';
    $student_number = $student_info['student_number'] ?? 'N/A';
    $student_year   = $student_info['year_level'] ?? '2nd Year';
    $student_is_org_member = is_student_organization_member($conn, $user_id);
    $student_member_clubs  = [];

    // Fetch the specific organization(s) where the student's application was approved/endorsed by the adviser
    $mc_stmt = $conn->prepare("
        SELECT DISTINCT c.id, c.name, c.code, c.category, c.program, c.sub_category, c.adviser_name,
               COALESCE(u_adv.first_name, '') as adv_first, COALESCE(u_adv.last_name, '') as adv_last
        FROM clubs c
        LEFT JOIN users u_adv ON u_adv.id = c.adviser_user_id
        WHERE c.id IN (
            SELECT club_id FROM club_memberships 
            WHERE user_id = ? AND (status IN ('Active', 'Approved') OR adviser_review IN ('Endorsed', 'Approved') OR role IN ('President', 'Vice President', 'Secretary', 'Treasurer', 'Auditor', 'PRO', 'Public Relations Officer', 'Officer'))
            UNION
            SELECT club_id FROM club_applications 
            WHERE user_id = ? AND (adviser_status IN ('Endorsed', 'Approved') OR adviser_review IN ('Endorsed', 'Approved') OR status = 'Approved')
        )
        ORDER BY c.name ASC
    ");
    if ($mc_stmt) {
        $mc_stmt->bind_param('ii', $user_id, $user_id);
        $mc_stmt->execute();
        $mc_res = $mc_stmt->get_result();
        while ($mc = $mc_res->fetch_assoc()) {
            $student_member_clubs[] = $mc;
        }
        $mc_stmt->close();
    }
} else {
    $student_is_org_member = true;
    $student_member_clubs  = [];
}

// ── 2. ADVISER ASSIGNED ORGANIZATION ─────────────────────────────────
$adviser_club = null;
if ($sess_role === 'club_adviser') {
    $assigned_clubs = get_user_assigned_clubs($conn, $user_id, $sess_role);
    $adviser_club = !empty($assigned_clubs) ? $assigned_clubs[0] : null;
}

// ── 3. FETCH STUDENT'S EXISTING VOLUNTEER APPLICATIONS & LOGS ─────────
$my_volunteer_logs = [];
$my_applied_opps   = []; // opp_id => status
$total_verified_hours = 0.0;
$total_pending_hours  = 0.0;

if ($sess_role === 'student') {
    $v_stmt = $conn->prepare("
        SELECT vl.*, c.name as club_name, c.code as club_code, e.venue, e.event_date
        FROM volunteer_logs vl
        LEFT JOIN clubs c ON c.id = vl.club_id
        LEFT JOIN events e ON e.id = vl.event_id
        WHERE vl.user_id = ?
        ORDER BY vl.created_at DESC
    ");
    if ($v_stmt) {
        $v_stmt->bind_param('i', $user_id);
        $v_stmt->execute();
        $res = $v_stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $my_volunteer_logs[] = $row;
            if (!empty($row['opportunity_id'])) {
                $my_applied_opps[$row['opportunity_id']] = $row;
            }
            if ($row['status'] === 'Verified') {
                $total_verified_hours += (float)$row['hours'];
            } elseif ($row['status'] === 'Pending Verification') {
                $total_pending_hours += (float)$row['hours'];
            }
        }
        $v_stmt->close();
    }
}

// ── 4. FETCH VOLUNTEER OPPORTUNITIES (Filtered by Adviser of that Organization) ──
$opportunities = [];
if ($sess_role === 'student') {
    // Opportunities must be fetched for the organization(s) where the student is an approved member (approved by that organization's adviser)
    if (!empty($student_member_clubs)) {
        $club_ids = array_map(function($c) { return (int)$c['id']; }, $student_member_clubs);
        $in_clause = implode(',', $club_ids);
        $opp_query = "
            SELECT vo.*, e.title as event_title, e.event_date, e.venue, e.description as event_desc,
                   c.id as club_id, c.name as club_name, c.code as club_code, c.category as club_category,
                   c.program as club_program, c.sub_category as club_sub_category,
                   c.adviser_name,
                   (SELECT COUNT(*) FROM volunteer_logs vl WHERE vl.opportunity_id = vo.id AND vl.status IN ('Verified', 'Pending Verification')) as current_volunteers
            FROM volunteer_opportunities vo
            JOIN events e ON e.id = vo.event_id
            JOIN clubs c ON c.id = vo.club_id
            WHERE vo.status = 'Open' 
              AND (e.status IS NULL OR e.status NOT IN ('Cancelled', 'Rejected'))
              AND vo.club_id IN ($in_clause)
            ORDER BY e.event_date ASC, vo.id ASC
        ";
        $opp_res = $conn->query($opp_query);
        if ($opp_res) {
            while ($o = $opp_res->fetch_assoc()) {
                $elig = checkVolunteerEligibility(
                    $student_course,
                    $o['club_category'],
                    $o['club_program'],
                    $o['club_sub_category'],
                    $o['target_program']
                );
                $o['is_eligible'] = $elig['eligible'];
                $o['eligibility_reason'] = $elig['reason'];
                $opportunities[] = $o;
            }
        }
    }
} else {
    // Club adviser sees roles for their assigned club; Admin & SSC see all
    $club_filter = "";
    if ($sess_role === 'club_adviser' && $adviser_club) {
        $club_filter = "AND vo.club_id = " . (int)$adviser_club['id'];
    }
    $opp_query = "
        SELECT vo.*, e.title as event_title, e.event_date, e.venue, e.description as event_desc,
               c.id as club_id, c.name as club_name, c.code as club_code, c.category as club_category,
               c.program as club_program, c.sub_category as club_sub_category,
               c.adviser_name,
               (SELECT COUNT(*) FROM volunteer_logs vl WHERE vl.opportunity_id = vo.id AND vl.status IN ('Verified', 'Pending Verification')) as current_volunteers
        FROM volunteer_opportunities vo
        JOIN events e ON e.id = vo.event_id
        JOIN clubs c ON c.id = vo.club_id
        WHERE vo.status = 'Open' AND e.status IN ('Approved', 'Upcoming', 'Pending SSC', 'Pending Admin')
        $club_filter
        ORDER BY e.event_date ASC, vo.id ASC
    ";
    $opp_res = $conn->query($opp_query);
    if ($opp_res) {
        while ($o = $opp_res->fetch_assoc()) {
            $o['is_eligible'] = true;
            $o['eligibility_reason'] = 'Authorized Staff View';
            $opportunities[] = $o;
        }
    }
}

// ── Categorize opportunities to match Organization Directory structure ──
$academic_opps    = [];
$talent_opps      = [];
$independent_opps = [];

foreach ($opportunities as $opp) {
    $cat = strtolower(trim($opp['club_category'] ?? ''));
    $sub = trim($opp['club_sub_category'] ?? '');
    if ($cat === 'academic') {
        $academic_opps[] = $opp;
    } elseif (in_array($cat, ['cultural', 'sports']) || in_array($sub, ['Department Based Talent Group', 'Talent Center'])) {
        $talent_opps[] = $opp;
    } else {
        $independent_opps[] = $opp;
    }
}

// ── Card Renderer Helper matching club_directory.php .org-card style ──
if (!function_exists('renderVolunteerOppCard')) {
    function renderVolunteerOppCard(array $opp, ?array $my_app, string $student_course, string $sess_role): string {
        $has_applied = !empty($my_app);
        $app_status  = $has_applied ? $my_app['status'] : null;
        $cat_slug    = strtolower($opp['club_category'] ?? '');
        if (in_array($cat_slug, ['cultural', 'sports'])) {
            $cat_slug = 'talent';
        } elseif ($cat_slug !== 'academic') {
            $cat_slug = 'independent';
        }

        $event_date_formatted = $opp['event_date']
            ? date('M d, Y', strtotime($opp['event_date'])) . ' &bull; ' . date('g:i A', strtotime($opp['event_date']))
            : 'TBA';

        $search_blob = htmlspecialchars(strtolower(
            ($opp['role_name'] ?? '') . ' ' .
            ($opp['event_title'] ?? '') . ' ' .
            ($opp['club_name'] ?? '') . ' ' .
            ($opp['club_code'] ?? '') . ' ' .
            ($opp['target_program'] ?? '') . ' ' .
            ($opp['venue'] ?? '')
        ), ENT_QUOTES);

        $opp_id              = (int)$opp['id'];
        $role_name_escaped   = htmlspecialchars(addslashes($opp['role_name'] ?? ''));
        $event_title_escaped = htmlspecialchars(addslashes($opp['event_title'] ?? ''));
        $club_name_escaped   = htmlspecialchars(addslashes($opp['club_name'] ?? ''));
        $club_code_escaped   = htmlspecialchars(addslashes($opp['club_code'] ?? ''));
        $hours_float         = (float)($opp['hours'] ?? 0);

        ob_start();
        ?>
        <div class="org-card vol-opp-card"
             data-search="<?= $search_blob ?>"
             data-category="<?= htmlspecialchars($cat_slug) ?>"
             data-eligible="<?= $opp['is_eligible'] ? '1' : '0' ?>"
             style="cursor:default;">

          <!-- Top Row: Club Acronym Badge + Credit Hours Pill -->
          <div style="display:flex; justify-content:space-between; align-items:center; gap:6px;">
            <span class="org-card-acronym" title="<?= htmlspecialchars($opp['club_name']) ?>"><?= htmlspecialchars($opp['club_code']) ?></span>
            <span style="background:#eff6ff; color:#1d4ed8; font-size:0.65rem; font-weight:800; padding:2.5px 8px; border-radius:12px; border:1px solid #bfdbfe; display:inline-flex; align-items:center; gap:3.5px; white-space:nowrap;">
              <i class="fa-solid fa-clock" style="color:#2563eb;"></i> <?= number_format($opp['hours'], 1) ?> hrs
            </span>
          </div>

          <!-- Role Name (Bold) -->
          <div class="org-card-name" style="font-size:0.82rem; font-weight:800; color:#0f172a; line-height:1.25;" title="<?= htmlspecialchars($opp['role_name']) ?>">
            <?= htmlspecialchars($opp['role_name']) ?>
          </div>

          <!-- Event Title -->
          <div class="org-card-type" style="font-size:0.68rem; color:#2563eb; font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;" title="<?= htmlspecialchars($opp['event_title']) ?>">
            <i class="fa-solid fa-calendar-check" style="font-size:0.62rem;"></i> <?= htmlspecialchars($opp['event_title']) ?>
          </div>

          <!-- Compact Event Metadata: Venue, Date, Slots -->
          <div style="font-size:0.68rem; color:#64748b; display:flex; flex-direction:column; gap:2.5px; margin-top:2px; line-height:1.3;">
            <div style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;" title="<?= htmlspecialchars($opp['venue'] ?: 'Campus Grounds') ?>">
              <i class="fa-solid fa-location-dot" style="width:12px; color:#2563eb; font-size:0.65rem;"></i> <?= htmlspecialchars($opp['venue'] ?: 'Campus Grounds') ?>
            </div>
            <div>
              <i class="fa-solid fa-calendar-day" style="width:12px; color:#2563eb; font-size:0.65rem;"></i> <?= $event_date_formatted ?>
            </div>
            <div>
              <i class="fa-solid fa-users" style="width:12px; color:#2563eb; font-size:0.65rem;"></i> <?= (int)$opp['current_volunteers'] ?> of <?= (int)$opp['slots'] ?> slots filled
            </div>
          </div>

          <!-- Action Button matching .org-card-qr-btn -->
          <?php if ($sess_role === 'student'): ?>
            <?php if ($has_applied): ?>
              <?php if ($app_status === 'Verified'): ?>
                <button type="button" class="org-card-qr-btn" style="background:#dcfce7 !important; border-color:#86efac !important; color:#15803d !important; cursor:default;" disabled>
                  <i class="fa-solid fa-circle-check"></i> Verified
                </button>
              <?php elseif ($app_status === 'Pending Verification'): ?>
                <button type="button" class="org-card-qr-btn org-status-pending" style="cursor:default;" disabled title="Application submitted and awaiting adviser review">
                  <i class="fa-solid fa-clock"></i> Waiting for Approval
                </button>
              <?php else: ?>
                <button type="button" class="org-card-qr-btn" style="background:#fef2f2 !important; border-color:#fecaca !important; color:#b91c1c !important; cursor:default;" disabled>
                  <i class="fa-solid fa-circle-xmark"></i> <?= htmlspecialchars($app_status) ?>
                </button>
              <?php endif; ?>
            <?php else: ?>
              <?php if ($opp['is_eligible']): ?>
                <button type="button" class="org-card-qr-btn" style="background:#2563eb !important; border-color:#2563eb !important; color:#ffffff !important;"
                        onclick="openApplyVolunteerModal(<?= $opp_id ?>, '<?= $role_name_escaped ?>', '<?= $event_title_escaped ?>', '<?= $club_name_escaped ?>', '<?= $club_code_escaped ?>', <?= $hours_float ?>)">
                  <i class="fa-solid fa-hand-holding-heart"></i> Volunteer
                </button>
              <?php else: ?>
                <button type="button" class="org-card-qr-btn" style="background:#f1f5f9 !important; border-color:#e2e8f0 !important; color:#94a3b8 !important; cursor:not-allowed;" disabled title="<?= htmlspecialchars($opp['eligibility_reason']) ?>">
                  <i class="fa-solid fa-ban"></i> Ineligible
                </button>
              <?php endif; ?>
            <?php endif; ?>
          <?php else: ?>
            <button type="button" class="org-card-qr-btn" style="background:#f1f5f9 !important; border-color:#e2e8f0 !important; color:#334155 !important;" onclick="alert('Posting Title: <?= $role_name_escaped ?>\nTarget: <?= htmlspecialchars(addslashes($opp['target_program'])) ?>\nSlots: <?= (int)$opp['current_volunteers'] ?> of <?= (int)$opp['slots'] ?> filled')">
              <i class="fa-solid fa-eye"></i> View Role Info
            </button>
          <?php endif; ?>

        </div>
        <?php
        return ob_get_clean();
    }
}

// ── 5. FETCH ADVISER PENDING & VERIFIED QUEUE ─────────────────────────
$adviser_pending_queue = [];
$adviser_verified_list = [];
$adviser_total_hours_approved = 0.0;

if ($sess_role === 'club_adviser' && $adviser_club) {
    $club_id_adv = (int)$adviser_club['id'];

    // Pending applications for this adviser's club
    $p_stmt = $conn->prepare("
        SELECT vl.*, e.venue, e.event_date, c.name as club_name, c.code as club_code,
               c.category as club_category, c.program as club_program, c.sub_category as club_sub_category
        FROM volunteer_logs vl
        JOIN events e ON e.id = vl.event_id
        JOIN clubs c ON c.id = vl.club_id
        WHERE vl.club_id = ? AND vl.status = 'Pending Verification'
        ORDER BY vl.created_at ASC
    ");
    if ($p_stmt) {
        $p_stmt->bind_param('i', $club_id_adv);
        $p_stmt->execute();
        $p_res = $p_stmt->get_result();
        while ($pr = $p_res->fetch_assoc()) {
            // Check student program match against adviser's club
            $pr_club_cat = $pr['club_category'] ?? ($adviser_club['category'] ?? '');
            $pr_club_prog = $pr['club_program'] ?? ($adviser_club['program'] ?? '');
            $pr_club_sub = $pr['club_sub_category'] ?? ($adviser_club['sub_category'] ?? '');
            $pr_target_prog = !empty($pr_club_prog) ? $pr_club_prog : 'All';

            $pr_elig = checkVolunteerEligibility(
                $pr['course'] ?? '',
                $pr_club_cat,
                $pr_club_prog,
                $pr_club_sub,
                $pr_target_prog
            );
            $pr['program_match'] = $pr_elig['eligible'];
            $pr['program_match_note'] = $pr_elig['reason'];
            $adviser_pending_queue[] = $pr;
        }
        $p_stmt->close();
    }

    // Verified volunteers
    $vfd_stmt = $conn->prepare("
        SELECT vl.*, e.venue, e.event_date, c.name as club_name, c.code as club_code, c.program as club_program, c.category as club_category, c.adviser_name,
               u_adv.first_name as adv_first, u_adv.last_name as adv_last
        FROM volunteer_logs vl
        JOIN events e ON e.id = vl.event_id
        JOIN clubs c ON c.id = vl.club_id
        LEFT JOIN users u_adv ON u_adv.id = vl.verified_by
        WHERE vl.club_id = ? AND vl.status = 'Verified'
        ORDER BY vl.verified_at DESC
    ");
    if ($vfd_stmt) {
        $vfd_stmt->bind_param('i', $club_id_adv);
        $vfd_stmt->execute();
        $vfd_res = $vfd_stmt->get_result();
        while ($vr = $vfd_res->fetch_assoc()) {
            $norm = normalizeProgram($vr['course'] ?? '');
            $vr['program_code'] = $norm['code'] ?: 'OTHER';
            $vr['program_disc'] = $norm['disc'] ?: 'General';
            $adv_fullname = trim(($vr['adv_first'] ?? '') . ' ' . ($vr['adv_last'] ?? ''));
            $vr['adviser_display_name'] = $adv_fullname ?: ($vr['adviser_name'] ?: ($adviser_club['adviser_name'] ?? 'Faculty Adviser'));
            $adviser_verified_list[] = $vr;
            $adviser_total_hours_approved += (float)$vr['hours'];
        }
        $vfd_stmt->close();
    }
} elseif (in_array($sess_role, ['ssc', 'admin'])) {
    // SSC / Admin Institutional Oversight (Approved Volunteers by Program & Pending Tracking)
    $p_res = $conn->query("
        SELECT vl.*, e.venue, e.event_date, c.name as club_name, c.code as club_code, c.category as club_category, c.program as club_program, c.sub_category as club_sub_category,
               c.adviser_name,
               u_adv_c.first_name as adv_first, u_adv_c.last_name as adv_last
        FROM volunteer_logs vl
        JOIN events e ON e.id = vl.event_id
        JOIN clubs c ON c.id = vl.club_id
        LEFT JOIN users u_adv_c ON u_adv_c.id = c.adviser_user_id
        WHERE vl.status = 'Pending Verification'
        ORDER BY vl.created_at ASC
    ");
    if ($p_res) {
        while ($pr = $p_res->fetch_assoc()) {
            $pr_elig = checkVolunteerEligibility(
                $pr['course'] ?? '',
                $pr['club_category'] ?? '',
                $pr['club_program'] ?? '',
                $pr['club_sub_category'] ?? '',
                !empty($pr['club_program']) ? $pr['club_program'] : 'All'
            );
            $pr['program_match'] = $pr_elig['eligible'];
            $pr['program_match_note'] = $pr_elig['reason'];
            $adv_fullname = trim(($pr['adv_first'] ?? '') . ' ' . ($pr['adv_last'] ?? ''));
            $pr['adviser_display_name'] = $adv_fullname ?: ($pr['adviser_name'] ?: 'Faculty Adviser');
            $adviser_pending_queue[] = $pr;
        }
    }

    $vfd_res = $conn->query("
        SELECT vl.*, e.venue, e.event_date, c.name as club_name, c.code as club_code, c.program as club_program, c.category as club_category, c.adviser_name,
               u_adv.first_name as adv_first, u_adv.last_name as adv_last
        FROM volunteer_logs vl
        JOIN events e ON e.id = vl.event_id
        JOIN clubs c ON c.id = vl.club_id
        LEFT JOIN users u_adv ON u_adv.id = vl.verified_by
        WHERE vl.status = 'Verified'
        ORDER BY vl.verified_at DESC
    ");
    if ($vfd_res) {
        while ($vr = $vfd_res->fetch_assoc()) {
            $norm = normalizeProgram($vr['course'] ?? '');
            $vr['program_code'] = $norm['code'] ?: 'OTHER';
            $vr['program_disc'] = $norm['disc'] ?: 'General';
            $adv_fullname = trim(($vr['adv_first'] ?? '') . ' ' . ($vr['adv_last'] ?? ''));
            $vr['adviser_display_name'] = $adv_fullname ?: ($vr['adviser_name'] ?: 'Faculty Adviser');
            $adviser_verified_list[] = $vr;
            $adviser_total_hours_approved += (float)$vr['hours'];
        }
    }
}

// ── 6. COMPUTE ACADEMIC PROGRAM BREAKDOWN FOR VERIFIED VOLUNTEERS ─────
$programs_breakdown = [];
foreach ($adviser_verified_list as $vr) {
    $pCode = $vr['program_code'] ?? 'OTHER';
    if (!isset($programs_breakdown[$pCode])) {
        $programs_breakdown[$pCode] = [
            'code'  => $pCode,
            'name'  => $vr['course'] ?: $pCode,
            'disc'  => $vr['program_disc'] ?? 'General',
            'count' => 0,
            'hours' => 0.0
        ];
    }
    $programs_breakdown[$pCode]['count']++;
    $programs_breakdown[$pCode]['hours'] += (float)$vr['hours'];
}
ksort($programs_breakdown);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>Volunteer Hours – BCP Co-Curricular Management System</title>
  <link rel="stylesheet" href="../css/dashboard.css?v=<?= filemtime(__DIR__ . '/../css/dashboard.css') ?>"/>
  <link rel="stylesheet" href="../css/page-loader.css"/>
  <link rel="stylesheet" href="../vendor/fontawesome/css/all.min.css"/>
  <meta name="loader-logo" content="../images/BCP_LOGO.png"/>
  <script src="../js/page-loader.js"></script>
  <!-- jsPDF & AutoTable for client-side PDF downloads -->
  <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js"></script>
  <style>
    /* Export Dropdown & Action Controls */
    .btn-export-group {
      position: relative;
      display: inline-block;
    }
    .btn-export-main {
      height: 38px;
      padding: 0 15px;
      background: #2563eb;
      color: #ffffff;
      border: none;
      border-radius: 8px;
      font-size: 0.82rem;
      font-weight: 700;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      cursor: pointer;
      transition: all 0.15s ease;
      box-shadow: 0 1px 3px rgba(37,99,235,0.2);
    }
    .btn-export-main:hover {
      background: #1d4ed8;
      box-shadow: 0 3px 8px rgba(37,99,235,0.25);
    }
    .export-dropdown-menu {
      display: none;
      position: absolute;
      top: calc(100% + 6px);
      right: 0;
      left: auto;
      background: #ffffff;
      min-width: 250px;
      border-radius: 10px;
      box-shadow: 0 14px 30px -4px rgba(15,23,42,0.18), 0 6px 12px -4px rgba(15,23,42,0.1);
      border: 1px solid #e2e8f0;
      z-index: 1050;
      overflow: hidden;
      animation: fadeIn 0.14s ease-out;
    }
    @media (max-width: 960px) {
      .export-dropdown-menu {
        left: 0;
        right: auto;
      }
    }
    .export-dropdown-menu.show {
      display: block;
    }
    .export-menu-header {
      padding: 9px 14px 6px;
      font-size: 0.70rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.6px;
      color: #94a3b8;
      background: #f8fafc;
      border-bottom: 1px solid #f1f5f9;
    }
    .export-menu-item {
      display: flex;
      align-items: center;
      gap: 12px;
      padding: 10px 14px;
      font-size: 0.82rem;
      font-weight: 600;
      color: #334155;
      text-decoration: none;
      cursor: pointer;
      background: transparent;
      border: none;
      width: 100%;
      text-align: left;
      transition: background 0.12s ease;
      box-sizing: border-box;
    }
    .export-menu-item:hover {
      background: #f1f5f9;
      color: #0f172a;
    }
    .export-item-title {
      font-weight: 700;
      line-height: 1.2;
      color: #1e293b;
    }
    .export-item-sub {
      font-size: 0.70rem;
      font-weight: 500;
      color: #64748b;
      margin-top: 1px;
    }
    .export-menu-divider {
      height: 1px;
      background: #e2e8f0;
      margin: 3px 0;
    }

    /* ── Volunteer Hours Theme & Typography ── */
    .vol-container { width: 100%; max-width: 100%; margin: 0; }
    
    .vol-kpi-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
      gap: 16px;
      margin-bottom: 24px;
    }
    .vol-kpi-card {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 14px;
      padding: 18px 20px;
      display: flex;
      align-items: center;
      gap: 16px;
      box-shadow: 0 1px 3px rgba(0,0,0,0.04);
      transition: transform 0.2s, box-shadow 0.2s;
    }
    .vol-kpi-card:hover {
      transform: translateY(-2px);
      box-shadow: 0 6px 16px rgba(0,0,0,0.06);
    }
    .vol-kpi-icon {
      width: 48px;
      height: 48px;
      border-radius: 12px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.35rem;
      flex-shrink: 0;
    }
    .vol-kpi-val { font-size: 1.55rem; font-weight: 900; color: #0f172a; line-height: 1.1; }
    .vol-kpi-lbl { font-size: 0.78rem; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; margin-top: 3px; }

    /* ── Category Filter Pills (matching Organization Directory) ── */
    .cat-filter-pill {
      background: #f1f5f9;
      border: 1.5px solid #e2e8f0;
      color: #64748b;
      border-radius: 20px;
      padding: 6px 16px;
      font-size: 0.8rem;
      font-weight: 600;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      transition: all 0.15s;
    }
    .cat-filter-pill:hover {
      border-color: #2563eb;
      color: #2563eb;
      background: #eff6ff;
    }
    .cat-filter-pill.active {
      background: #1a3a8c;
      color: #fff;
      border-color: transparent;
    }

    /* ── Program Filter Pills & Badges (SSC & Admin Oversight) ── */
    .prog-filter-pill {
      background: #f8fafc;
      border: 1.5px solid #cbd5e1;
      color: #475569;
      border-radius: 20px;
      padding: 6px 14px;
      font-size: 0.78rem;
      font-weight: 700;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      transition: all 0.15s ease;
      white-space: nowrap;
    }
    .prog-filter-pill:hover {
      border-color: #2563eb;
      color: #2563eb;
      background: #eff6ff;
    }
    .prog-filter-pill.active {
      background: #1e3a8a;
      color: #ffffff;
      border-color: #1e3a8a;
      box-shadow: 0 2px 4px rgba(30, 58, 138, 0.25);
    }
    .badge-program {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 3px 8px;
      border-radius: 6px;
      font-size: 0.72rem;
      font-weight: 800;
      letter-spacing: 0.3px;
    }
    .badge-prog-BSIT { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
    .badge-prog-BSCS { background: #eef2ff; color: #4338ca; border: 1px solid #c7d2fe; }
    .badge-prog-BSIS { background: #f0fdfa; color: #0f766e; border: 1px solid #99f6e4; }
    .badge-prog-BSHM { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
    .badge-prog-BSTM { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
    .badge-prog-BSAIS { background: #fdf4ff; color: #86198f; border: 1px solid #f5d0fe; }
    .badge-prog-BSBA { background: #fff7ed; color: #c2410c; border: 1px solid #ffedd5; }
    .badge-prog-BSOA { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; }
    .badge-prog-BSE { background: #faf5ff; color: #6b21a8; border: 1px solid #e9d5ff; }
    .badge-prog-default { background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; }

    /* ── Directory Search Box ── */
    .org-search-box {
      position: relative;
      display: inline-flex;
      align-items: center;
      min-width: 260px;
      flex: 1;
      max-width: 380px;
    }
    .org-search-box input {
      width: 100%;
      background: #ffffff;
      border: 1.5px solid #cbd5e1;
      border-radius: 20px;
      padding: 7px 34px 7px 36px;
      font-size: 0.82rem;
      color: #1e293b;
      font-weight: 500;
      transition: all 0.2s ease;
      outline: none;
      box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
    }
    .org-search-box input:focus {
      border-color: #2563eb;
      box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
    }
    .org-search-box .org-search-icon {
      position: absolute;
      left: 13px;
      font-size: 0.82rem;
      color: #94a3b8;
      pointer-events: none;
    }
    .org-search-box .org-search-clear {
      position: absolute;
      right: 8px;
      background: none;
      border: none;
      color: #94a3b8;
      font-size: 0.82rem;
      cursor: pointer;
      padding: 4px 6px;
      border-radius: 50%;
      display: none;
      align-items: center;
      justify-content: center;
      transition: color 0.15s;
    }
    .org-search-box .org-search-clear:hover {
      color: #ef4444;
    }

    /* ── Organization Directory Card Layout & Grid ── */
    .org-directory-wrap {
      display: flex;
      flex-direction: column;
      gap: 20px;
    }
    .org-category-section {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 14px;
      overflow: hidden;
      box-shadow: 0 1px 3px rgba(0,0,0,0.04);
    }
    .org-category-header {
      display: flex;
      align-items: center;
      gap: 12px;
      padding: 14px 20px;
      background: #1a3a8c;
      border-radius: 14px 14px 0 0;
      margin-bottom: 0;
    }
    .org-category-header .cat-icon {
      width: 38px;
      height: 38px;
      background: rgba(255,255,255,0.15);
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.1rem;
      color: #fff;
      flex-shrink: 0;
    }
    .org-category-header .cat-info {
      flex: 1;
    }
    .org-category-header .cat-title {
      font-size: 0.95rem;
      font-weight: 800;
      color: #fff;
      letter-spacing: 0.01em;
    }
    .org-category-header .cat-sub {
      font-size: 0.72rem;
      color: rgba(255,255,255,0.72);
      margin-top: 2px;
    }
    .org-category-header .cat-count {
      background: rgba(255,255,255,0.2);
      color: #fff;
      font-size: 0.72rem;
      font-weight: 700;
      padding: 4px 10px;
      border-radius: 20px;
      border: 1px solid rgba(255,255,255,0.25);
    }
    .org-subcategory {
      background: #fff;
      border-top: none;
      padding: 16px 20px 8px;
    }
    .org-cards-grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
      gap: 16px;
      width: 100%;
      padding-bottom: 8px;
    }
    .org-card {
      background: #ffffff;
      border: 1.5px solid #e2e8f0;
      border-radius: 12px;
      padding: 16px 14px 14px;
      display: flex;
      flex-direction: column;
      gap: 8px;
      cursor: default;
      transition: all 0.2s cubic-bezier(0.16,1,0.3,1);
      position: relative;
      overflow: hidden;
      min-height: 240px;
      box-shadow: 0 1px 3px rgba(0,0,0,0.02);
    }
    .org-card::before {
      content: '';
      position: absolute;
      top: 0;
      left: 0;
      right: 0;
      height: 3px;
      background: #2563eb;
      opacity: 0;
      transition: opacity 0.2s ease;
    }
    .org-card:hover {
      border-color: #93c5fd;
      background: #ffffff;
      box-shadow: 0 6px 20px rgba(37,99,235,0.12);
      transform: translateY(-2px);
    }
    .org-card:hover::before {
      opacity: 1;
    }
    .org-card-acronym {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      background: #1a3a8c;
      color: #fff;
      font-size: 0.62rem;
      font-weight: 800;
      padding: 4px 8px;
      border-radius: 6px;
      letter-spacing: 0.04em;
      align-self: flex-start;
      max-width: 140px;
      text-align: center;
      line-height: 1.3;
    }
    .org-card-name {
      font-size: 0.78rem;
      font-weight: 700;
      color: #0f172a;
      line-height: 1.35;
    }
    .org-card-type {
      font-size: 0.68rem;
      color: #94a3b8;
      font-weight: 500;
    }
    .org-card-qr-btn {
      margin-top: auto;
      background: #2563eb !important;
      border: 1px solid #2563eb !important;
      color: #ffffff !important;
      border-radius: 8px;
      padding: 7px 12px;
      font-size: 0.74rem;
      font-weight: 700 !important;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      width: 100%;
      box-sizing: border-box;
      transition: all 0.15s;
    }
    .org-card-qr-btn:hover:not(:disabled) {
      filter: brightness(0.95);
      transform: translateY(-1px);
    }
    .org-card-qr-btn.org-status-pending {
      background: #fffbeb !important;
      border-color: #fde68a !important;
      color: #b45309 !important;
      cursor: default !important;
      box-shadow: none !important;
    }
    .org-card-qr-btn.org-status-member {
      background: #f0fdf4 !important;
      border-color: #bbf7d0 !important;
      color: #166534 !important;
      cursor: default !important;
      box-shadow: none !important;
    }

    /* ── Empty State ── */
    .org-no-results {
      display: none;
      text-align: center;
      padding: 40px 20px;
      background: #ffffff;
      border-radius: 16px;
      border: 1.5px dashed #cbd5e1;
      margin-top: 15px;
      box-shadow: 0 2px 4px rgba(0,0,0,0.02);
    }
    .org-no-results-icon {
      font-size: 2.4rem !important;
      color: #94a3b8;
      margin-bottom: 12px;
      display: inline-block;
    }
    .org-no-results h3 {
      font-size: 1.1rem;
      font-weight: 800;
      color: #1e293b;
      margin: 0 0 6px;
    }
    .org-no-results p {
      font-size: 0.85rem;
      color: #64748b;
      margin: 0 0 16px;
    }
    .org-reset-btn {
      border-color: #2563eb !important;
      color: #2563eb !important;
      background: #eff6ff !important;
      padding: 6px 16px !important;
      font-size: 0.8rem !important;
      gap: 6px !important;
    }

    /* ── Buttons & Badges ── */
    .vol-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      padding: 10px 18px;
      border-radius: 10px;
      font-size: 0.86rem;
      font-weight: 700;
      cursor: pointer;
      border: none;
      transition: all 0.2s ease;
      text-decoration: none;
      font-family: inherit;
    }
    .vol-btn-primary {
      background: #2563eb;
      color: #ffffff;
      box-shadow: 0 2px 8px rgba(37,99,235,0.25);
    }
    .vol-btn-primary:hover {
      background: #1d4ed8;
      transform: translateY(-1px);
      box-shadow: 0 4px 14px rgba(37,99,235,0.35);
    }
    .vol-btn-secondary {
      background: #eff6ff;
      color: #1d4ed8;
      border: 1px solid #bfdbfe;
    }
    .vol-btn-secondary:hover {
      background: #dbeafe;
      color: #1e40af;
    }
    .vol-btn-disabled {
      background: #f1f5f9;
      color: #94a3b8;
      border: 1px solid #cbd5e1;
      cursor: not-allowed;
    }

    .vol-badge {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      font-size: 0.75rem;
      font-weight: 800;
      padding: 4px 10px;
      border-radius: 20px;
      letter-spacing: 0.3px;
    }
    .vol-badge-verified { background: #dcfce7; color: #15803d; border: 1px solid #86efac; }
    .vol-badge-pending  { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
    .vol-badge-rejected { background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; }

    /* ── Card-Style Navigation Tabs (Single Line Fitted) ── */
    .vol-nav-toolbar {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 12px;
      margin-bottom: 20px;
      flex-wrap: nowrap;
      overflow-x: auto;
      -webkit-overflow-scrolling: touch;
      scrollbar-width: none;
      padding-bottom: 2px;
    }
    .vol-nav-toolbar::-webkit-scrollbar {
      display: none;
    }
    .vol-nav-tabs {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: nowrap;
      margin-bottom: 0;
      padding-bottom: 0;
      border-bottom: none;
      flex-shrink: 0;
    }
    .vol-nav-tab {
      background: #ffffff;
      border: 1.5px solid #e2e8f0;
      border-radius: 9px;
      padding: 7px 13px;
      font-size: 0.81rem;
      font-weight: 700;
      color: #334155;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      transition: all 0.18s ease;
      box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
      white-space: nowrap;
      text-decoration: none;
      outline: none;
      flex-shrink: 0;
    }
    .vol-nav-tab:hover {
      background: #f8fafc;
      border-color: #cbd5e1;
      color: #0f172a;
      transform: translateY(-1px);
      box-shadow: 0 2px 5px rgba(0, 0, 0, 0.05);
    }
    .vol-nav-tab.active {
      background: #1e3a8a;
      border-color: #1e3a8a;
      color: #ffffff;
      box-shadow: 0 3px 8px rgba(30, 58, 138, 0.20);
      transform: translateY(-1px);
    }
    .vol-nav-tab .tab-icon {
      font-size: 0.90rem;
      transition: color 0.18s ease;
    }
    .vol-nav-tab.active .tab-icon {
      color: #93c5fd !important;
    }
    .vol-nav-tab .tab-badge {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      min-width: 20px;
      height: 19px;
      padding: 0 5px;
      border-radius: 9999px;
      font-size: 0.70rem;
      font-weight: 800;
      background: #f1f5f9;
      color: #475569;
      transition: all 0.18s ease;
      line-height: 1;
    }
    .vol-nav-tab.active .tab-badge {
      background: rgba(255, 255, 255, 0.22);
      color: #ffffff;
    }

    /* ── Modals ── */
    .modal-overlay {
      position: fixed; inset: 0;
      background: rgba(15,23,42,0.68);
      backdrop-filter: blur(4px);
      display: none; align-items: center; justify-content: center;
      z-index: 99999; padding: 20px; overflow-y: auto;
    }
    .modal-card {
      background: #ffffff;
      border-radius: 18px;
      max-width: 640px;
      width: 100%;
      box-shadow: 0 25px 50px -12px rgba(0,0,0,0.25);
      border: 1px solid #e2e8f0;
      position: relative;
      overflow: hidden;
      margin: auto;
    }

    @media (max-width: 640px) {
      .modal-overlay {
        padding: 10px;
        align-items: flex-end;
      }
      .modal-card {
        border-radius: 16px 16px 0 0;
        max-height: 90vh;
        max-height: 90dvh;
        overflow-y: auto;
      }
      .vol-kpi-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
        gap: 8px !important;
      }
      .vol-kpi-card {
        padding: 10px 12px !important;
        gap: 10px !important;
      }
      .vol-kpi-icon {
        width: 38px !important;
        height: 38px !important;
        font-size: 1rem !important;
      }
      .vol-kpi-val {
        font-size: 1.15rem !important;
      }
      .vol-kpi-lbl {
        font-size: 0.70rem !important;
      }
    }
    @media (max-width: 380px) {
      .vol-kpi-grid {
        grid-template-columns: 1fr !important;
      }
    }
  </style>
</head>
<body>
<?php require_once __DIR__ . '/../shared/sidebar.php'; ?>

<div class="main">
  <!-- Topbar -->
  <div class="topbar">
    <button class="hamburger" id="hamburgerBtn" aria-label="Toggle sidebar"><i class="fa-solid fa-bars"></i></button>
    <span class="topbar-spacer"></span>
    <div class="topbar-right">
      <div class="search-wrap" id="topbarSearchWrap">
        <i class="fa-solid fa-magnifying-glass search-icon"></i>
        <input type="text" placeholder="Search modules, events, clubs..." autocomplete="off" />
        <button type="button" class="search-clear-btn" aria-label="Clear search"><i class="fa-solid fa-xmark"></i></button>
      </div>
      <button class="topbar-chat-btn" id="chatFabBtn" title="Inter-Club Messenger" type="button"><i class="fa-solid fa-comment-dots"></i><span class="chat-unread-badge" id="chatUnreadBadge" style="display:none;"></span></button>
      <?php if (($sess_role ?? $_SESSION['role'] ?? '') === 'student'): ?>
      <button class="topbar-qr-btn" id="qrFabBtn" title="QR Code Center" type="button"><i class="fa-solid fa-qrcode"></i></button>
      <?php endif; ?>
      <a href="../dashboard/account.php" class="avatar" id="avatarBtn" title="Account Settings">
        <?php if (!empty($sess_pic) && file_exists(__DIR__ . '/../uploads/avatars/' . $sess_pic)): ?>
          <img src="../uploads/avatars/<?= htmlspecialchars($sess_pic) ?>" alt="Profile"/>
        <?php else: ?>
          <?= $sess_initial ?>
        <?php endif; ?>
      </a>
    </div>
  </div><!-- end topbar -->

  <div class="content">

    <!-- Page Title Bar (System Standard Layout) -->
    <div class="page-title-bar" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px; padding:12px 20px;">
      <div>
        <h2 class="page-title" style="margin:0; font-size:1.25rem; font-weight:800; color:#0f172a; display:flex; align-items:center; gap:8px;">
          <i class="fa-solid fa-hand-holding-heart" style="color:#2563eb;"></i>
          <?= $sess_role === 'student' ? 'Event Volunteer Hours &amp; Community Service' : ($sess_role === 'club_adviser' ? htmlspecialchars($adviser_club['code'] ?? 'Org') . ' Volunteer Verifications' : 'Volunteer Hours &amp; Community Service') ?>
        </h2>
        <div style="font-size:0.75rem; color:#64748b; margin-top:2px;">
          <?php if ($sess_role === 'student'): ?>
            Enrolled Program: <strong style="color:#1e293b;"><?= htmlspecialchars($student_course) ?></strong> (<?= htmlspecialchars($student_year) ?>)
            <?php if (!empty($student_member_clubs)): ?>
              &bull; Member of:
              <?php foreach ($student_member_clubs as $sc): ?>
                <span class="vol-badge" style="background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; font-size:0.75rem; padding:2px 8px; margin-left:4px;">
                  <i class="fa-solid fa-check"></i> <?= htmlspecialchars($sc['name']) ?> (Adviser: <?= htmlspecialchars($sc['adviser_name'] ?: trim($sc['adv_first'] . ' ' . $sc['adv_last']) ?: 'Club Adviser') ?>)
                </span>
              <?php endforeach; ?>
            <?php endif; ?>
          <?php else: ?>
            Official Co-Curricular Student Development &amp; Hours Accreditation
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="content-body vol-container">

      <?php if ($sess_role === 'student' && !$student_is_org_member): ?>
        <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:16px; padding:60px 24px; text-align:center; max-width:620px; margin:40px auto; box-shadow:0 4px 6px -1px rgba(0,0,0,0.05);">
          <div style="width:72px; height:72px; border-radius:50%; background:#eff6ff; color:#2563eb; display:flex; align-items:center; justify-content:center; font-size:2rem; margin:0 auto 20px;">
            <i class="fa-solid fa-hand-holding-heart"></i>
          </div>
          <h3 style="font-size:1.35rem; font-weight:800; color:#0f172a; margin-bottom:12px;">Organization Membership Required</h3>
          <p style="color:#64748b; font-size:0.92rem; line-height:1.6; margin-bottom:24px;">
            The <strong>Volunteer Hours &amp; Community Service</strong> module is reserved for members of an accredited student organization. To participate in event volunteer activities and earn official verified service hours, your membership application must first be approved by the Club Adviser.
          </p>
          <div style="display:flex; justify-content:center; gap:12px; flex-wrap:wrap;">
            <a href="club_directory.php" class="vol-btn vol-btn-primary" style="text-decoration:none; display:inline-flex; align-items:center; gap:8px; padding:10px 20px; border-radius:8px; font-weight:700;">
              <i class="fa-solid fa-sitemap"></i> Explore Student Organizations
            </a>
            <a href="dashboard.php" class="vol-btn vol-btn-secondary" style="text-decoration:none; display:inline-flex; align-items:center; gap:8px; padding:10px 20px; border-radius:8px; font-weight:600;">
              <i class="fa-solid fa-arrow-left"></i> Return to Dashboard
            </a>
          </div>
        </div>
      <?php else: ?>

      <!-- KPI Summary Cards -->
      <div class="vol-kpi-grid">
        <?php if ($sess_role === 'student'): ?>
          <div class="vol-kpi-card" style="cursor:pointer;" onclick="openMyServiceLogModal()" title="View Verified Service Hours and Records">
            <div class="vol-kpi-icon" style="background:#eff6ff; color:#1d4ed8;"><i class="fa-solid fa-award"></i></div>
            <div>
              <div class="vol-kpi-val" style="color:#1d4ed8;"><?= number_format($total_verified_hours, 1) ?>h</div>
              <div class="vol-kpi-lbl">Total Verified Hours</div>
            </div>
          </div>
          <div class="vol-kpi-card">
            <div class="vol-kpi-icon" style="background:#fef3c7; color:#b45309;"><i class="fa-solid fa-clock-rotate-left"></i></div>
            <div>
              <div class="vol-kpi-val" style="color:#b45309;"><?= number_format($total_pending_hours, 1) ?>h</div>
              <div class="vol-kpi-lbl">Pending Adviser Review</div>
            </div>
          </div>
          <div class="vol-kpi-card">
            <div class="vol-kpi-icon" style="background:#eff6ff; color:#2563eb;"><i class="fa-solid fa-hand-holding-heart"></i></div>
            <div>
              <div class="vol-kpi-val" style="color:#2563eb;"><?= count($opportunities) ?></div>
              <div class="vol-kpi-lbl">Event Opportunities</div>
            </div>
          </div>
          <div class="vol-kpi-card" style="cursor:pointer;" onclick="openMyServiceLogModal()" title="View My Volunteer Applications and Receipts">
            <div class="vol-kpi-icon" style="background:#eff6ff; color:#1e40af;"><i class="fa-solid fa-list-check"></i></div>
            <div>
              <div class="vol-kpi-val" style="color:#1e40af;"><?= count($my_volunteer_logs) ?></div>
              <div class="vol-kpi-lbl">My Applications</div>
            </div>
          </div>
        <?php else: ?>
          <div class="vol-kpi-card">
            <div class="vol-kpi-icon" style="background:#fef3c7; color:#b45309;"><i class="fa-solid fa-user-clock"></i></div>
            <div>
              <div class="vol-kpi-val" style="color:#b45309;"><?= count($adviser_pending_queue) ?></div>
              <div class="vol-kpi-lbl">Pending Verifications</div>
            </div>
          </div>
          <div class="vol-kpi-card">
            <div class="vol-kpi-icon" style="background:#dcfce7; color:#15803d;"><i class="fa-solid fa-circle-check"></i></div>
            <div>
              <div class="vol-kpi-val" style="color:#15803d;"><?= count($adviser_verified_list) ?></div>
              <div class="vol-kpi-lbl">Verified Volunteers</div>
            </div>
          </div>
          <div class="vol-kpi-card">
            <div class="vol-kpi-icon" style="background:#eff6ff; color:#1d4ed8;"><i class="fa-solid fa-clock"></i></div>
            <div>
              <div class="vol-kpi-val"><?= number_format($adviser_total_hours_approved, 1) ?>h</div>
              <div class="vol-kpi-lbl">Total Hours Credited</div>
            </div>
          </div>
          <div class="vol-kpi-card">
            <div class="vol-kpi-icon" style="background:#f5f3ff; color:#7c3aed;"><i class="fa-solid fa-calendar-check"></i></div>
            <div>
              <div class="vol-kpi-val"><?= count($opportunities) ?></div>
              <div class="vol-kpi-lbl">Available Role Posts</div>
            </div>
          </div>
        <?php endif; ?>
      </div>

      <!-- Navigation Tabs & Action Toolbar (Only for Faculty Advisers and Admin Queue) -->
      <!-- Navigation Card Tabs & Action Toolbar (Single Line Fitted) -->
      <?php if ($sess_role !== 'student'): ?>
      <div class="vol-nav-toolbar">
        <div class="vol-nav-tabs">
          <?php if (in_array($sess_role, ['ssc', 'admin'])): ?>
            <button type="button" class="vol-nav-tab active" id="tabBtnVerifiedRoster" onclick="switchVolTab('verifiedRoster')" title="Approved Volunteers by Program">
              <i class="fa-solid fa-graduation-cap tab-icon" style="color:#2563eb;"></i>
              <span>Approved Volunteers</span>
              <span class="tab-badge"><?= count($adviser_verified_list) ?></span>
            </button>
            <button type="button" class="vol-nav-tab" id="tabBtnPending" onclick="switchVolTab('pending')" title="Pending Adviser Approvals">
              <i class="fa-solid fa-clock-rotate-left tab-icon" style="color:#d97706;"></i>
              <span>Pending Approvals</span>
              <span class="tab-badge"><?= count($adviser_pending_queue) ?></span>
            </button>
            <button type="button" class="vol-nav-tab" id="tabBtnOpportunities" onclick="switchVolTab('opportunities')" title="Event Role Postings">
              <i class="fa-solid fa-grip tab-icon" style="color:#7c3aed;"></i>
              <span>Role Postings</span>
              <span class="tab-badge"><?= count($opportunities) ?></span>
            </button>
          <?php else: ?>
            <button type="button" class="vol-nav-tab active" id="tabBtnPending" onclick="switchVolTab('pending')" title="Pending Verifications Queue">
              <i class="fa-solid fa-clock-rotate-left tab-icon" style="color:#d97706;"></i>
              <span>Pending Verifications</span>
              <span class="tab-badge"><?= count($adviser_pending_queue) ?></span>
            </button>
            <button type="button" class="vol-nav-tab" id="tabBtnOpportunities" onclick="switchVolTab('opportunities')" title="Event Role Postings">
              <i class="fa-solid fa-grip tab-icon" style="color:#7c3aed;"></i>
              <span>Role Postings</span>
              <span class="tab-badge"><?= count($opportunities) ?></span>
            </button>
            <button type="button" class="vol-nav-tab" id="tabBtnVerifiedRoster" onclick="switchVolTab('verifiedRoster')" title="Verified Volunteers Roster">
              <i class="fa-solid fa-clipboard-check tab-icon" style="color:#16a34a;"></i>
              <span>Verified Roster</span>
              <span class="tab-badge"><?= count($adviser_verified_list) ?></span>
            </button>
          <?php endif; ?>
        </div>

        <?php if (in_array($sess_role, ['club_adviser', 'ssc', 'admin'])): ?>
        <div style="display:flex; gap:8px; align-items:center; flex-shrink:0;">
          <!-- Export Report Dropdown Group -->
          <div class="btn-export-group">
            <button type="button" class="btn-export-main" style="height:35px; padding:0 13px; font-size:0.80rem; border-radius:9px;" onclick="toggleExportMenu('volunteerExportMenu')" title="Download volunteer records in PDF, Excel, or CSV">
              <i class="fa-solid fa-cloud-arrow-down"></i>
              <span>Export Volunteers</span>
              <i class="fa-solid fa-chevron-down" style="font-size:0.65rem; margin-left:3px;"></i>
            </button>
            <div id="volunteerExportMenu" class="export-dropdown-menu">
              <div class="export-menu-header">
                Volunteer Records Export
              </div>
              <button type="button" class="export-menu-item" onclick="exportVolunteerPDF()">
                <i class="fa-solid fa-file-pdf" style="color:#dc2626; font-size:1.05rem;"></i>
                <div>
                  <div class="export-item-title">Download PDF (.pdf)</div>
                  <div class="export-item-sub">Formal print-ready accreditation report</div>
                </div>
              </button>
              <button type="button" class="export-menu-item" onclick="exportVolunteerExcel()">
                <i class="fa-solid fa-file-excel" style="color:#16a34a; font-size:1.05rem;"></i>
                <div>
                  <div class="export-item-title">Download Excel (.xlsx)</div>
                  <div class="export-item-sub">Structured spreadsheet format</div>
                </div>
              </button>
              <button type="button" class="export-menu-item" onclick="exportVolunteerCSV()">
                <i class="fa-solid fa-file-csv" style="color:#2563eb; font-size:1.05rem;"></i>
                <div>
                  <div class="export-item-title">Download CSV (.csv)</div>
                  <div class="export-item-sub">Raw UTF-8 delimited dataset</div>
                </div>
              </button>
              <div class="export-menu-divider"></div>
              <button type="button" class="export-menu-item" onclick="printVolunteerReport()">
                <i class="fa-solid fa-print" style="color:#475569; font-size:1.05rem;"></i>
                <div>
                  <div class="export-item-title">Print Volunteer Roster</div>
                  <div class="export-item-sub">Official paper / browser printout</div>
                </div>
              </button>
            </div>
          </div>

          <?php if ($sess_role === 'club_adviser'): ?>
          <button type="button" class="vol-btn vol-btn-primary" style="height:35px; padding:0 14px; font-size:0.80rem; border-radius:9px; font-weight:700; display:inline-flex; align-items:center; gap:7px; white-space:nowrap;" onclick="openCreateOpportunityModal()">
            <i class="fa-solid fa-plus-circle"></i> Propose Volunteer Role
          </button>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <!-- ══════════════════════════════════════════════════════════
           TAB 1: EVENT VOLUNTEER OPPORTUNITIES (PER CARD)
      ══════════════════════════════════════════════════════════ -->
      <div id="tabContentOpportunities" style="display:<?= $sess_role === 'student' ? 'block' : 'none' ?>;">
        <?php if ($sess_role === 'club_adviser'): ?>
          <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:14px; padding:16px 20px; margin-bottom:18px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; box-shadow:0 1px 3px rgba(0,0,0,0.03);">
            <div>
              <h3 style="margin:0; font-size:1.05rem; font-weight:800; color:#0f172a; display:flex; align-items:center; gap:8px;">
                <i class="fa-solid fa-hand-holding-heart" style="color:#2563eb;"></i> Organization Volunteer Opportunities
              </h3>
              <p style="margin:2px 0 0 0; font-size:0.78rem; color:#64748b;">
                Propose and publish event volunteer roles for your organization (<?= htmlspecialchars($adviser_club['code'] ?? 'CSSEC') ?>). Recognized student officers and student members will instantly see and apply for these roles.
              </p>
            </div>
            <button type="button" class="vol-btn vol-btn-primary" style="height:36px; padding:0 15px; font-size:0.82rem; border-radius:9px; font-weight:700; display:inline-flex; align-items:center; gap:8px;" onclick="openCreateOpportunityModal()">
              <i class="fa-solid fa-plus-circle"></i> Propose Volunteer Role
            </button>
          </div>
        <?php endif; ?>

        <?php if (empty($opportunities)): ?>
          <div style="background:#ffffff; border:1.5px dashed #cbd5e1; border-radius:16px; padding:48px 20px; text-align:center; color:#64748b;">
            <i class="fa-solid fa-calendar-xmark" style="font-size:2.8rem; color:#cbd5e1; margin-bottom:14px; display:block;"></i>
            <h3 style="margin:0 0 6px 0; color:#0f172a;">No Active Volunteer Roles Posted</h3>
            <p style="margin:0; font-size:0.88rem;">
              <?= $sess_role === 'club_adviser' ? 'You have not proposed any volunteer roles for upcoming events yet. Click "Propose Volunteer Role" to create one.' : (!empty($student_member_clubs) ? 'The adviser of your organization (' . htmlspecialchars(implode(', ', array_column($student_member_clubs, 'name'))) . ') has not posted any active volunteer opportunities yet.' : 'Approved event volunteer roles will appear here once published by your organization adviser.') ?>
            </p>
            <?php if ($sess_role === 'club_adviser'): ?>
              <div style="margin-top:16px;">
                <button type="button" class="vol-btn vol-btn-primary" style="padding:10px 20px; font-size:0.88rem; border-radius:10px; font-weight:700; display:inline-flex; align-items:center; gap:8px;" onclick="openCreateOpportunityModal()">
                  <i class="fa-solid fa-plus-circle"></i> Propose Volunteer Role
                </button>
              </div>
            <?php endif; ?>
          </div>
        <?php else: ?>
          <div class="org-cards-grid" id="volCardsGrid">
            <?php foreach ($opportunities as $opp): ?>
              <?= renderVolunteerOppCard($opp, $my_applied_opps[$opp['id']] ?? null, $student_course, $sess_role) ?>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

      </div><!-- end tab opportunities -->





      <!-- ══════════════════════════════════════════════════════════
           TAB 3: ADVISER PENDING VERIFICATION QUEUE
      ══════════════════════════════════════════════════════════ -->
      <?php if ($sess_role !== 'student'): ?>
      <div id="tabContentPending" style="display:<?= in_array($sess_role, ['ssc', 'admin']) ? 'none' : 'block' ?>;">
        <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:16px; padding:24px; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
          <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; flex-wrap:wrap; gap:12px;">
            <div>
              <h3 style="margin:0; font-size:1.15rem; font-weight:800; color:#0f172a;">
                <i class="fa-solid fa-user-clock" style="color:#d97706;"></i> 
                <?= in_array($sess_role, ['ssc', 'admin']) ? 'Campus-Wide Student Volunteer Applications (Adviser Action Queue)' : 'Student Volunteer Applications Awaiting Adviser Verification' ?>
              </h3>
              <p style="margin:3px 0 0 0; font-size:0.8rem; color:#64748b;">
                <?= in_array($sess_role, ['ssc', 'admin']) 
                    ? 'Institutional Oversight: Monitoring student volunteer applications across campus organizations. Official verification and accreditation are conducted exclusively by designated faculty organization advisers.' 
                    : 'Verify student eligibility based on enrolled course and program before approving credited co-curricular hours.' ?>
              </p>
            </div>
            <div>
              <span class="vol-badge vol-badge-pending" style="font-size:0.85rem; padding:6px 14px;">
                <?= count($adviser_pending_queue) ?> Awaiting Adviser Action
              </span>
            </div>
          </div>

          <?php if (empty($adviser_pending_queue)): ?>
            <div style="text-align:center; padding:50px 20px; color:#64748b; border:1.5px dashed #cbd5e1; border-radius:12px;">
              <i class="fa-solid fa-circle-check" style="font-size:2.8rem; color:#86efac; margin-bottom:12px; display:block;"></i>
              <h4 style="margin:0 0 4px 0; color:#0f172a;">All Caught Up!</h4>
              <p style="margin:0; font-size:0.85rem;">No student volunteer requests are currently awaiting adviser verification.</p>
            </div>
          <?php else: ?>
            <div class="table-wrap" style="overflow-x:auto;">
              <table style="width:100%; border-collapse:collapse; font-size:0.85rem;">
                <thead>
                  <tr style="background:#f8fafc; color:#475569; font-weight:800; text-transform:uppercase; letter-spacing:0.5px; border-bottom:2px solid #e2e8f0;">
                    <th style="padding:12px 14px; text-align:left;">Student Volunteer</th>
                    <th style="padding:12px 14px; text-align:left;">Course &bull; Program Match</th>
                    <th style="padding:12px 14px; text-align:left;">Event &bull; Role</th>
                    <th style="padding:12px 14px; text-align:center;">Hours</th>
                    <th style="padding:12px 14px; text-align:center;">Date Submitted</th>
                    <th style="padding:12px 14px; text-align:right;"><?= ($sess_role === 'club_adviser') ? 'Adviser Action' : 'Approval Status &amp; Assigned Adviser' ?></th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($adviser_pending_queue as $q): ?>
                    <tr style="border-bottom:1px solid #f1f5f9;" id="pendingRow_<?= $q['id'] ?>">
                      <td style="padding:14px;">
                        <div style="font-weight:800; color:#0f172a; font-size:0.92rem;"><?= htmlspecialchars($q['student_name']) ?></div>
                        <div style="font-size:0.75rem; color:#64748b; margin-top:2px;">ID: <strong><?= htmlspecialchars($q['student_number'] ?: 'N/A') ?></strong></div>
                      </td>
                      <td style="padding:14px;">
                        <div style="font-weight:700; color:#1e293b;"><?= htmlspecialchars($q['course'] ?: 'General Program') ?></div>
                        <div style="font-size:0.75rem; margin-top:3px;">
                          <?php if (!empty($q['program_match'])): ?>
                            <span style="color:#15803d; font-weight:700;"><i class="fa-solid fa-circle-check"></i> <?= htmlspecialchars($q['program_match_note']) ?></span>
                          <?php else: ?>
                            <span style="color:#b45309; font-weight:700;"><i class="fa-solid fa-triangle-exclamation"></i> <?= htmlspecialchars($q['program_match_note'] ?? 'Non-Program Applicant') ?></span>
                          <?php endif; ?>
                        </div>
                      </td>
                      <td style="padding:14px;">
                        <div style="font-weight:800; color:#1e3a8a; font-size:0.9rem;"><?= htmlspecialchars($q['volunteer_role']) ?></div>
                        <div style="font-size:0.78rem; color:#475569; margin-top:2px; font-weight:600;">
                          <i class="fa-solid fa-calendar-day"></i> <?= htmlspecialchars($q['event_title']) ?>
                        </div>
                        <?php if (!empty($q['notes'])): ?>
                          <div style="font-size:0.72rem; color:#64748b; font-style:italic; margin-top:3px;">
                            "<?= htmlspecialchars($q['notes']) ?>"
                          </div>
                        <?php endif; ?>
                      </td>
                      <td style="padding:14px; text-align:center;">
                        <span style="font-weight:900; color:#15803d; font-size:1rem;"><?= number_format((float)$q['hours'], 1) ?>h</span>
                      </td>
                      <td style="padding:14px; text-align:center; color:#64748b; font-size:0.8rem;">
                        <?= date('M d, Y', strtotime($q['created_at'])) ?>
                      </td>
                      <td style="padding:14px; text-align:right;">
                        <?php if ($sess_role === 'club_adviser'): ?>
                          <div style="display:flex; justify-content:flex-end; gap:8px;">
                            <button type="button" class="vol-btn vol-btn-primary" style="padding:7px 14px; font-size:0.8rem;" 
                                    onclick="openVerifyModal(<?= (int)$q['id'] ?>, '<?= htmlspecialchars(addslashes($q['student_name'])) ?>', '<?= htmlspecialchars(addslashes($q['volunteer_role'])) ?>', '<?= htmlspecialchars(addslashes($q['event_title'])) ?>', <?= (float)$q['hours'] ?>)">
                              <i class="fa-solid fa-check"></i> Verify Role
                            </button>
                            <button type="button" class="vol-btn" style="background:#fee2e2; color:#b91c1c; border:1px solid #fca5a5; padding:7px 12px; font-size:0.8rem;" 
                                    onclick="rejectVolunteerApplication(<?= (int)$q['id'] ?>, '<?= htmlspecialchars(addslashes($q['student_name'])) ?>')">
                              <i class="fa-solid fa-xmark"></i> Reject
                            </button>
                          </div>
                        <?php else: ?>
                          <!-- SSC & Admin: Purely read-only monitoring; approval is exclusively handled by Faculty Adviser -->
                          <div style="display:inline-flex; flex-direction:column; align-items:flex-end; gap:3px;">
                            <span style="display:inline-flex; align-items:center; gap:5px; background:#fffbeb; color:#b45309; border:1px solid #fde68a; padding:5px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;">
                              <i class="fa-solid fa-clock-rotate-left"></i> Awaiting Adviser Approval
                            </span>
                            <span style="font-size:0.72rem; color:#64748b;">
                              Adviser: <strong style="color:#1e293b;"><?= htmlspecialchars($q['adviser_display_name'] ?? 'Faculty Adviser') ?></strong>
                            </span>
                          </div>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- ══════════════════════════════════════════════════════════
           TAB 4: ADVISER VERIFIED VOLUNTEERS ROSTER (PER PROGRAM)
      ══════════════════════════════════════════════════════════ -->
      <div id="tabContentVerifiedRoster" style="display:<?= in_array($sess_role, ['ssc', 'admin']) ? 'block' : 'none' ?>;">
        <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:16px; padding:24px; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
          <!-- Tab Header -->
          <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px; flex-wrap:wrap; gap:12px;">
            <div>
              <h3 style="margin:0; font-size:1.15rem; font-weight:800; color:#0f172a; display:flex; align-items:center; gap:8px;">
                <i class="fa-solid <?= in_array($sess_role, ['ssc', 'admin']) ? 'fa-graduation-cap' : 'fa-clipboard-check' ?>" style="color:<?= in_array($sess_role, ['ssc', 'admin']) ? '#2563eb' : '#16a34a' ?>;"></i>
                <?= in_array($sess_role, ['ssc', 'admin']) ? 'Approved Volunteers by Academic Program' : 'Official Verified Volunteers Roster' ?>
              </h3>
              <p style="margin:3px 0 0 0; font-size:0.8rem; color:#64748b;">
                <?= in_array($sess_role, ['ssc', 'admin'])
                    ? 'Registry of adviser-approved student volunteers, grouped and filtered by enrolled academic program.'
                    : 'Permanent co-curricular volunteer hours record accredited by faculty advisers.' ?>
              </p>
            </div>
            <div>
              <span class="vol-badge vol-badge-verified" style="font-size:0.82rem; padding:6px 14px; font-weight:700;">
                <i class="fa-solid fa-circle-check"></i> <?= count($adviser_verified_list) ?> Approved Volunteers &bull; <?= number_format($adviser_total_hours_approved, 1) ?>h Credited
              </span>
            </div>
          </div>

          <?php if (in_array($sess_role, ['ssc', 'admin']) && !empty($programs_breakdown)): ?>
            <!-- Clean Unified Filter Toolbar (Pills + Search) -->
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:18px; padding-bottom:14px; border-bottom:1px solid #f1f5f9;">
              <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                <button type="button" class="prog-filter-pill active" id="progPill_all" onclick="filterProg('all', this)">
                  <i class="fa-solid fa-layer-group"></i> All Programs (<?= count($adviser_verified_list) ?>)
                </button>
                <?php foreach ($programs_breakdown as $p): ?>
                  <button type="button" class="prog-filter-pill" id="progPill_<?= htmlspecialchars($p['code']) ?>" onclick="filterProg('<?= htmlspecialchars($p['code']) ?>', this)">
                    <span class="badge-program badge-prog-<?= htmlspecialchars($p['code']) ?>" style="padding:1px 5px; font-size:0.68rem;"><?= htmlspecialchars($p['code']) ?></span>
                    <?= (int)$p['count'] ?>
                  </button>
                <?php endforeach; ?>
              </div>

              <div class="org-search-box" style="max-width:300px; min-width:220px;">
                <i class="fa-solid fa-magnifying-glass org-search-icon"></i>
                <input type="text" id="verifiedSearchInput" placeholder="Search volunteer, program, role..." oninput="handleVerifiedSearch(this.value)"/>
                <button type="button" class="org-search-clear" id="clearVerifiedSearchBtn" onclick="clearVerifiedSearch()"><i class="fa-solid fa-xmark"></i></button>
              </div>
            </div>
          <?php endif; ?>

          <?php if (empty($adviser_verified_list)): ?>
            <div style="text-align:center; padding:45px 20px; color:#64748b; border:1.5px dashed #cbd5e1; border-radius:12px;">
              <i class="fa-solid fa-folder-open" style="font-size:2.5rem; color:#cbd5e1; margin-bottom:10px; display:block;"></i>
              <h4 style="margin:0 0 4px 0; color:#0f172a;">No Verified Records Found</h4>
              <p style="margin:0; font-size:0.85rem;">Once volunteer applications are verified by their organization faculty advisers, they will appear here.</p>
            </div>
          <?php else: ?>
            <div class="table-wrap" style="overflow-x:auto;">
              <table style="width:100%; border-collapse:collapse; font-size:0.85rem;" id="verifiedVolunteersTable">
                <thead>
                  <tr style="background:#f8fafc; color:#475569; font-weight:800; font-size:0.74rem; text-transform:uppercase; letter-spacing:0.5px; border-bottom:2px solid #e2e8f0;">
                    <th style="padding:12px 14px; text-align:left; width:18%;">Student Volunteer</th>
                    <th style="padding:12px 14px; text-align:left; width:22%;">Academic Program</th>
                    <th style="padding:12px 14px; text-align:left; width:16%;">Host Organization</th>
                    <th style="padding:12px 14px; text-align:left; width:18%;">Event &bull; Role</th>
                    <th style="padding:12px 14px; text-align:center; width:6%;">Hours</th>
                    <th style="padding:12px 14px; text-align:left; width:12%;">Approved By</th>
                    <th style="padding:12px 14px; text-align:center; width:8%;">Status</th>
                    <th style="padding:12px 14px; text-align:right; width:8%;">Actions</th>
                  </tr>
                </thead>
                <tbody id="verifiedVolunteersTbody">
                  <?php foreach ($adviser_verified_list as $v): ?>
                    <?php
                      $pCode = $v['program_code'] ?? 'OTHER';
                      $searchBlob = htmlspecialchars(strtolower(
                          ($v['student_name'] ?? '') . ' ' .
                          ($v['student_number'] ?? '') . ' ' .
                          ($v['course'] ?? '') . ' ' .
                          $pCode . ' ' .
                          ($v['club_name'] ?? '') . ' ' .
                          ($v['club_code'] ?? '') . ' ' .
                          ($v['event_title'] ?? '') . ' ' .
                          ($v['volunteer_role'] ?? '') . ' ' .
                          ($v['adviser_display_name'] ?? '')
                      ), ENT_QUOTES);
                    ?>
                    <tr style="border-bottom:1px solid #f1f5f9;" class="verified-vol-row" data-program="<?= htmlspecialchars($pCode) ?>" data-search="<?= $searchBlob ?>">
                      <td style="padding:13px 14px;">
                        <div style="font-weight:700; color:#0f172a; font-size:0.88rem;"><?= htmlspecialchars($v['student_name']) ?></div>
                        <div style="font-size:0.74rem; color:#64748b; margin-top:2px;">ID: <strong><?= htmlspecialchars($v['student_number'] ?: 'N/A') ?></strong></div>
                      </td>
                      <td style="padding:13px 14px;">
                        <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                          <span class="badge-program badge-prog-<?= htmlspecialchars($pCode) ?>"><?= htmlspecialchars($pCode) ?></span>
                          <span style="font-weight:600; color:#1e293b; font-size:0.82rem; line-height:1.25;"><?= htmlspecialchars($v['course'] ?: 'General Program') ?></span>
                        </div>
                      </td>
                      <td style="padding:13px 14px;">
                        <div style="font-weight:700; color:#1e293b; font-size:0.83rem;"><?= htmlspecialchars($v['club_name']) ?></div>
                        <span style="background:#f1f5f9; color:#475569; font-size:0.70rem; font-weight:700; padding:1px 6px; border-radius:4px;"><?= htmlspecialchars($v['club_code']) ?></span>
                      </td>
                      <td style="padding:13px 14px;">
                        <div style="font-weight:700; color:#1e3a8a; font-size:0.84rem;"><?= htmlspecialchars($v['volunteer_role']) ?></div>
                        <div style="font-size:0.74rem; color:#64748b; margin-top:2px;"><i class="fa-solid fa-calendar-check" style="color:#2563eb;"></i> <?= htmlspecialchars($v['event_title']) ?></div>
                      </td>
                      <td style="padding:13px 14px; text-align:center;">
                        <span style="font-weight:800; color:#15803d; font-size:0.92rem;"><?= number_format((float)$v['hours'], 1) ?>h</span>
                      </td>
                      <td style="padding:13px 14px;">
                        <div style="font-weight:600; color:#0f172a; font-size:0.80rem;"><i class="fa-solid fa-user-check" style="color:#16a34a; font-size:0.75rem; margin-right:3px;"></i> <?= htmlspecialchars($v['adviser_display_name']) ?></div>
                        <div style="font-size:0.72rem; color:#64748b; margin-top:1px;"><?= $v['verified_at'] ? date('M d, Y', strtotime($v['verified_at'])) : 'Verified' ?></div>
                      </td>
                      <td style="padding:13px 14px; text-align:center;">
                        <span class="vol-badge vol-badge-verified" style="font-size:0.73rem; padding:3px 8px; white-space:nowrap;">
                          <i class="fa-solid fa-circle-check"></i> Approved
                        </span>
                      </td>
                      <td style="padding:13px 14px; text-align:right;">
                        <button type="button" class="vol-btn vol-btn-secondary" style="padding:5px 9px; font-size:0.74rem; white-space:nowrap;" onclick="viewVolunteerReceipt(<?= (int)$v['id'] ?>)" title="View official verified receipt">
                          <i class="fa-solid fa-file-invoice"></i> Receipt
                        </button>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>

              <!-- Filter empty state -->
              <div id="noVerifiedRowsMsg" style="display:none; text-align:center; padding:36px 20px; color:#64748b;">
                <i class="fa-solid fa-filter-circle-xmark" style="font-size:2rem; color:#cbd5e1; margin-bottom:8px; display:block;"></i>
                <div style="font-weight:700; color:#1e293b;">No Matching Approved Volunteers Found</div>
                <div style="font-size:0.8rem; margin-top:2px;">Try selecting another academic program or clearing your search query.</div>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>
      <?php endif; /* end student_is_org_member check */ ?>
    </div><!-- end content-body -->
  </div><!-- end content -->
  <div class="footer">eLearning Commons &copy; 2026 Bestlink College of the Philippines</div>
</div><!-- end main -->


<?php if ($sess_role === 'student'): ?>
<!-- ══════════════════════════════════════════════════════════════
     MODAL 0: STUDENT SERVICE LOG & OFFICIAL RECEIPTS
══════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="myServiceLogModal" onclick="if(event.target === this) closeModal('myServiceLogModal')">
  <div class="modal-card" style="max-width:920px; width:95%; max-height:90vh; overflow-y:auto; padding:0 !important;">
    <div style="height:6px; background:linear-gradient(90deg, #1e3a8a, #2563eb);"></div>
    <div style="padding:24px 28px;">
      <button type="button" onclick="closeModal('myServiceLogModal')" style="position:absolute; top:18px; right:18px; background:#f1f5f9; border:none; width:34px; height:34px; border-radius:50%; font-size:1.1rem; color:#64748b; cursor:pointer;" title="Close" aria-label="Close">
        <i class="fa-solid fa-xmark"></i>
      </button>

      <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; flex-wrap:wrap; gap:12px; padding-bottom:14px; border-bottom:1.5px solid #f1f5f9;">
        <div style="display:flex; align-items:center; gap:12px;">
          <div style="width:42px; height:42px; border-radius:12px; background:#eff6ff; color:#2563eb; display:flex; align-items:center; justify-content:center; font-size:1.25rem;">
            <i class="fa-solid fa-receipt"></i>
          </div>
          <div>
            <h3 style="margin:0; font-size:1.15rem; font-weight:800; color:#0f172a;">Official Volunteer Service History &amp; Credited Hours</h3>
            <p style="margin:2px 0 0 0; font-size:0.78rem; color:#64748b;">Every verified co-curricular role carries an official verification receipt and accreditation certificate.</p>
          </div>
        </div>
        <div>
          <span class="vol-badge" style="font-size:0.85rem; padding:6px 14px; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe;">
            <i class="fa-solid fa-award"></i> Total Credited: <?= number_format($total_verified_hours, 1) ?> Hours
          </span>
        </div>
      </div>

      <?php if (empty($my_volunteer_logs)): ?>
        <div style="text-align:center; padding:45px 20px; color:#64748b; border:1.5px dashed #cbd5e1; border-radius:12px;">
          <i class="fa-solid fa-inbox" style="font-size:2.5rem; color:#cbd5e1; margin-bottom:10px; display:block;"></i>
          <h4 style="margin:0 0 4px 0; color:#0f172a;">No Volunteer Applications Yet</h4>
          <p style="margin:0; font-size:0.85rem;">Browse available event cards on the main page to volunteer your service.</p>
        </div>
      <?php else: ?>
        <div class="table-wrap" style="overflow-x:auto;">
          <table style="width:100%; border-collapse:collapse; font-size:0.85rem;">
            <thead>
              <tr style="background:#f8fafc; color:#475569; font-weight:800; text-transform:uppercase; letter-spacing:0.5px; border-bottom:2px solid #e2e8f0;">
                <th style="padding:12px 14px; text-align:left;">Event &bull; Role</th>
                <th style="padding:12px 14px; text-align:left;">Organization</th>
                <th style="padding:12px 14px; text-align:center;">Date Applied</th>
                <th style="padding:12px 14px; text-align:center;">Hours</th>
                <th style="padding:12px 14px; text-align:center;">Status</th>
                <th style="padding:12px 14px; text-align:right;">Verification</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($my_volunteer_logs as $log): ?>
                <tr style="border-bottom:1px solid #f1f5f9;">
                  <td style="padding:14px;">
                    <div style="font-weight:800; color:#0f172a; font-size:0.92rem;"><?= htmlspecialchars($log['volunteer_role']) ?></div>
                    <div style="font-size:0.78rem; color:#2563eb; font-weight:600; margin-top:2px;">
                      <i class="fa-solid fa-calendar-day"></i> <?= htmlspecialchars($log['event_title']) ?>
                    </div>
                  </td>
                  <td style="padding:14px; font-weight:600; color:#334155;">
                    <span style="background:#eff6ff; border:1px solid #bfdbfe; color:#1e40af; font-weight:800; padding:2px 7px; border-radius:6px; font-size:0.75rem; margin-right:6px;">
                      <?= htmlspecialchars($log['club_code'] ?: 'BCP') ?>
                    </span>
                    <?= htmlspecialchars($log['club_name'] ?: 'Bestlink College') ?>
                  </td>
                  <td style="padding:14px; text-align:center; color:#64748b; font-size:0.8rem;">
                    <?= date('M d, Y', strtotime($log['created_at'])) ?>
                  </td>
                  <td style="padding:14px; text-align:center;">
                    <span style="font-weight:900; color:#0f172a; font-size:0.95rem;"><?= number_format((float)$log['hours'], 1) ?>h</span>
                  </td>
                  <td style="padding:14px; text-align:center;">
                    <?php if ($log['status'] === 'Verified'): ?>
                      <span class="vol-badge" style="background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe;"><i class="fa-solid fa-circle-check"></i> Verified</span>
                    <?php elseif ($log['status'] === 'Pending Verification'): ?>
                      <span class="vol-badge vol-badge-pending"><i class="fa-solid fa-clock-rotate-left"></i> Awaiting Review</span>
                    <?php else: ?>
                      <span class="vol-badge vol-badge-rejected"><i class="fa-solid fa-circle-xmark"></i> Rejected</span>
                    <?php endif; ?>
                  </td>
                  <td style="padding:14px; text-align:right;">
                    <?php if ($log['status'] === 'Verified'): ?>
                      <span class="vol-badge vol-badge-verified"><i class="fa-solid fa-circle-check"></i> Credited</span>
                    <?php else: ?>
                      <span style="font-size:0.75rem; color:#94a3b8; font-style:italic;">Pending Review</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <div style="display:flex; justify-content:flex-end; margin-top:20px; padding-top:14px; border-top:1px solid #e2e8f0;">
        <button type="button" class="vol-btn" style="background:#f1f5f9; color:#475569;" onclick="closeModal('myServiceLogModal')">Close</button>
      </div>

    </div>
  </div>
</div>
<?php endif; ?>


<!-- ══════════════════════════════════════════════════════════════
     MODAL 1: STUDENT VOLUNTEER APPLICATION MODAL
══════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="applyVolunteerModal" onclick="if(event.target === this) closeModal('applyVolunteerModal')">
  <div class="modal-card">
    <div style="height:6px; background:linear-gradient(90deg, #1e3a8a, #2563eb);"></div>
    <div style="padding:26px 28px;">
      <button type="button" onclick="closeModal('applyVolunteerModal')" style="position:absolute; top:18px; right:18px; background:#f1f5f9; border:none; width:34px; height:34px; border-radius:50%; font-size:1.1rem; color:#64748b; cursor:pointer;" title="Close" aria-label="Close">
        <i class="fa-solid fa-xmark"></i>
      </button>

      <div style="display:flex; align-items:center; gap:12px; margin-bottom:18px; padding-bottom:14px; border-bottom:1.5px solid #f1f5f9;">
        <div style="width:44px; height:44px; border-radius:12px; background:#eff6ff; color:#2563eb; display:flex; align-items:center; justify-content:center; font-size:1.3rem;">
          <i class="fa-solid fa-hand-holding-heart"></i>
        </div>
        <div>
          <h3 style="margin:0; font-size:1.15rem; font-weight:800; color:#0f172a;">Event Volunteer Application</h3>
          <div style="font-size:0.75rem; color:#64748b; margin-top:2px;">Co-Curricular Community Service Hours Program</div>
        </div>
      </div>

      <form id="applyVolunteerForm" onsubmit="submitVolunteerApplication(event)">
        <input type="hidden" name="action" value="apply_volunteer"/>
        <input type="hidden" name="opportunity_id" id="applyOppId" value=""/>
        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>"/>

        <!-- Details Summary Box -->
        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:16px; margin-bottom:18px; font-size:0.84rem;">
          <div style="margin-bottom:8px;">
            <span style="font-size:0.72rem; text-transform:uppercase; font-weight:800; color:#64748b;">Event &bull; Organization</span>
            <div style="font-weight:800; color:#0f172a; font-size:0.95rem; margin-top:2px;" id="applyEventTitle"></div>
            <div style="font-size:0.78rem; color:#2563eb; font-weight:700;" id="applyOrgName"></div>
          </div>
          <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-top:12px; border-top:1px dashed #cbd5e1; padding-top:10px;">
            <div>
              <span style="font-size:0.72rem; text-transform:uppercase; font-weight:800; color:#64748b;">Volunteer Role</span>
              <div style="font-weight:800; color:#1e3a8a; font-size:0.92rem; margin-top:2px;" id="applyRoleName"></div>
            </div>
            <div>
              <span style="font-size:0.72rem; text-transform:uppercase; font-weight:800; color:#64748b;">Credit Hours</span>
              <div style="font-weight:900; color:#0f172a; font-size:0.95rem; margin-top:2px;" id="applyHours"></div>
            </div>
          </div>
        </div>

        <!-- Student Voter / Volunteer Profile -->
        <div style="background:#eff6ff; border:1px solid #bfdbfe; border-radius:10px; padding:12px 16px; margin-bottom:18px; font-size:0.8rem; color:#1e40af;">
          <div style="font-weight:800; margin-bottom:2px;"><i class="fa-solid fa-id-card"></i> Student Applicant Profile:</div>
          <div><?= htmlspecialchars($student_info['first_name'] ?? $sess_first) ?> <?= htmlspecialchars($student_info['last_name'] ?? $sess_last) ?> &bull; <?= htmlspecialchars($student_course) ?> &bull; <?= htmlspecialchars($student_year) ?></div>
        </div>

        <!-- Optional Notes / Availability -->
        <div class="form-group" style="margin-bottom:20px;">
          <label style="display:block; font-size:0.78rem; font-weight:800; color:#475569; text-transform:uppercase; margin-bottom:6px;">
            Applicant Notes / Prior Experience (Optional)
          </label>
          <textarea name="notes" rows="3" placeholder="Briefly describe your availability or relevant background..." style="width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-family:inherit; font-size:0.85rem; box-sizing:border-box;"></textarea>
        </div>

        <div style="display:flex; justify-content:flex-end; gap:10px; border-top:1px solid #e2e8f0; padding-top:16px;">
          <button type="button" class="vol-btn" style="background:#f1f5f9; color:#475569;" onclick="closeModal('applyVolunteerModal')">Cancel</button>
          <button type="submit" id="applySubmitBtn" class="vol-btn vol-btn-primary">
            <i class="fa-solid fa-paper-plane"></i> Submit Volunteer Application
          </button>
        </div>
      </form>
    </div>
  </div>
</div>


<!-- ══════════════════════════════════════════════════════════════
     MODAL 2: ADVISER VOLUNTEER VERIFICATION MODAL
══════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="verifyVolunteerModal" onclick="if(event.target === this) closeModal('verifyVolunteerModal')">
  <div class="modal-card">
    <div style="height:6px; background:linear-gradient(90deg, #1e3a8a, #2563eb);"></div>
    <div style="padding:26px 28px;">
      <button type="button" onclick="closeModal('verifyVolunteerModal')" style="position:absolute; top:18px; right:18px; background:#f1f5f9; border:none; width:34px; height:34px; border-radius:50%; font-size:1.1rem; color:#64748b; cursor:pointer;" title="Close" aria-label="Close">
        <i class="fa-solid fa-xmark"></i>
      </button>

      <div style="display:flex; align-items:center; gap:12px; margin-bottom:18px; padding-bottom:14px; border-bottom:1.5px solid #f1f5f9;">
        <div style="width:44px; height:44px; border-radius:12px; background:#eff6ff; color:#2563eb; display:flex; align-items:center; justify-content:center; font-size:1.3rem;">
          <i class="fa-solid fa-circle-check"></i>
        </div>
        <div>
          <h3 style="margin:0; font-size:1.15rem; font-weight:800; color:#0f172a;">Adviser Volunteer Verification</h3>
          <div style="font-size:0.75rem; color:#64748b; margin-top:2px;">Faculty Oversight &amp; Service Hours Accreditation</div>
        </div>
      </div>

      <form id="verifyVolunteerForm" onsubmit="submitAdviserVerification(event)">
        <input type="hidden" name="action" value="verify_volunteer"/>
        <input type="hidden" name="log_id" id="verifyLogId" value=""/>
        <input type="hidden" name="decision" value="Verified"/>
        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>"/>

        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:16px; margin-bottom:18px; font-size:0.84rem;">
          <div style="margin-bottom:8px;">
            <span style="font-size:0.72rem; text-transform:uppercase; font-weight:800; color:#64748b;">Student Volunteer</span>
            <div style="font-weight:900; color:#0f172a; font-size:1rem; margin-top:2px;" id="verifyStudentName"></div>
          </div>
          <div style="margin-bottom:8px;">
            <span style="font-size:0.72rem; text-transform:uppercase; font-weight:800; color:#64748b;">Event &bull; Assigned Role</span>
            <div style="font-weight:800; color:#1e3a8a; margin-top:2px;" id="verifyEventRole"></div>
          </div>
          <div style="border-top:1px dashed #cbd5e1; padding-top:10px; margin-top:10px;">
            <label style="display:block; font-size:0.75rem; font-weight:800; color:#475569; text-transform:uppercase; margin-bottom:4px;">
              Service Hours to Credit:
            </label>
            <input type="number" step="0.5" min="0.5" max="50" name="hours" id="verifyHoursInput" style="width:120px; padding:8px 12px; border:1.5px solid #cbd5e1; border-radius:8px; font-weight:800; font-size:0.95rem; color:#15803d;"/>
          </div>
        </div>

        <div class="form-group" style="margin-bottom:20px;">
          <label style="display:block; font-size:0.78rem; font-weight:800; color:#475569; text-transform:uppercase; margin-bottom:6px;">
            Adviser Evaluation / Verification Remarks
          </label>
          <input type="text" name="verification_notes" value="Satisfactory volunteer performance verified by Organization Faculty Adviser." style="width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-family:inherit; font-size:0.85rem; box-sizing:border-box;"/>
        </div>

        <div style="display:flex; justify-content:flex-end; gap:10px; border-top:1px solid #e2e8f0; padding-top:16px;">
          <button type="button" class="vol-btn" style="background:#f1f5f9; color:#475569;" onclick="closeModal('verifyVolunteerModal')">Cancel</button>
          <button type="submit" id="verifySubmitBtn" class="vol-btn vol-btn-primary">
            <i class="fa-solid fa-stamp"></i> Officially Verify &amp; Credit Hours
          </button>
        </div>
      </form>
    </div>
  </div>
</div>


<!-- ══════════════════════════════════════════════════════════════
     MODAL 3: OFFICIAL DIGITAL VOLUNTEER RECEIPT / CERTIFICATE
══════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="volunteerReceiptModal" style="z-index:100001;" onclick="if(event.target === this) closeModal('volunteerReceiptModal')">
  <div class="modal-card" style="max-width:680px; padding:0 !important;">
    <div style="height:6px; background:linear-gradient(90deg, #1e3a8a, #2563eb);"></div>
    <div style="padding:28px 32px;">
      <button type="button" onclick="closeModal('volunteerReceiptModal')" style="position:absolute; top:18px; right:18px; background:#f1f5f9; border:none; width:34px; height:34px; border-radius:50%; font-size:1.1rem; color:#64748b; cursor:pointer;" title="Close Receipt" aria-label="Close">
        <i class="fa-solid fa-xmark"></i>
      </button>

      <!-- Institutional Header -->
      <div style="text-align:center; padding-bottom:18px; border-bottom:2px dashed #cbd5e1; margin-bottom:20px;">
        <div style="display:inline-flex; align-items:center; justify-content:center; gap:10px; margin-bottom:6px;">
          <div style="width:42px; height:42px; border-radius:50%; background:#1e3a8a; color:#fff; display:flex; align-items:center; justify-content:center; font-size:1.3rem;">
            <i class="fa-solid fa-hand-holding-heart"></i>
          </div>
          <div style="text-align:left;">
            <div style="font-size:1.05rem; font-weight:900; letter-spacing:0.5px; color:#0f172a; line-height:1.2;">BESTLINK COLLEGE OF THE PHILIPPINES</div>
            <div style="font-size:0.75rem; color:#64748b; font-weight:600;">Office of Student Affairs &bull; Co-Curricular Volunteer Services</div>
          </div>
        </div>
        <div>
          <div style="display:inline-block; margin-top:8px; background:#eff6ff; border:1.5px solid #bfdbfe; padding:6px 18px; border-radius:20px;">
            <span style="font-size:0.82rem; font-weight:800; color:#1d4ed8; letter-spacing:0.5px; display:inline-flex; align-items:center; gap:6px;">
              <i class="fa-solid fa-circle-check" style="color:#2563eb;"></i> OFFICIAL VOLUNTEER SERVICE CERTIFICATE
            </span>
          </div>
        </div>
        <div style="font-size:0.75rem; color:#64748b; margin-top:4px;">Electronic Community Service Record &bull; Faculty Adviser Verified</div>
      </div>

      <!-- Dynamic Receipt Body -->
      <div id="volunteerReceiptBody">
        <div style="text-align:center; padding:35px 20px; color:#64748b;">
          <i class="fa-solid fa-spinner fa-spin" style="font-size:1.8rem; color:#2563eb; margin-bottom:10px; display:block;"></i>
          Loading official volunteer verification record...
        </div>
      </div>

      <div style="display:flex; justify-content:space-between; align-items:center; margin-top:22px; padding-top:16px; border-top:1px solid #e2e8f0; flex-wrap:wrap; gap:10px;">
        <div style="font-size:0.75rem; color:#64748b;">
          <i class="fa-solid fa-lock" style="color:#2563eb;"></i> Cryptographically verified with SHA-256 seal
        </div>
        <div style="display:flex; gap:10px;">
          <button type="button" class="vol-btn vol-btn-primary" onclick="printVolunteerReceipt()">
            <i class="fa-solid fa-print"></i> Print / Save PDF
          </button>
          <button type="button" class="vol-btn" style="background:#f1f5f9; color:#475569;" onclick="closeModal('volunteerReceiptModal')">
            Close
          </button>
        </div>
      </div>

    </div>
  </div>
</div>


<!-- ══════════════════════════════════════════════════════════════
     MODAL 4: PROPOSE VOLUNTEER ROLE (Club Advisers Only)
══════════════════════════════════════════════════════════════ -->
<?php if ($sess_role === 'club_adviser'): ?>
<div class="modal-overlay" id="createOpportunityModal" onclick="if(event.target === this) closeModal('createOpportunityModal')">
  <div class="modal-card">
    <div style="height:6px; background:linear-gradient(90deg, #1e3a8a, #2563eb);"></div>
    <div style="padding:26px 28px;">
      <button type="button" onclick="closeModal('createOpportunityModal')" style="position:absolute; top:18px; right:18px; background:#f1f5f9; border:none; width:34px; height:34px; border-radius:50%; font-size:1.1rem; color:#64748b; cursor:pointer;" title="Close" aria-label="Close">
        <i class="fa-solid fa-xmark"></i>
      </button>

      <div style="display:flex; align-items:center; gap:12px; margin-bottom:18px; padding-bottom:14px; border-bottom:1.5px solid #f1f5f9;">
        <div style="width:44px; height:44px; border-radius:12px; background:#eff6ff; color:#2563eb; display:flex; align-items:center; justify-content:center; font-size:1.3rem;">
          <i class="fa-solid fa-plus-circle"></i>
        </div>
        <div>
          <h3 style="margin:0; font-size:1.15rem; font-weight:800; color:#0f172a;">Propose Volunteer Role</h3>
          <div style="font-size:0.75rem; color:#64748b; margin-top:2px;">Propose co-curricular roles for your organization events. Recognized student officers and student members can view and apply.</div>
        </div>
      </div>

      <form id="createOpportunityForm" onsubmit="submitCreateOpportunity(event)">
        <input type="hidden" name="action" value="create_opportunity"/>
        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>"/>

        <div class="form-group">
          <label style="display:block; font-size:0.78rem; font-weight:800; color:#475569; text-transform:uppercase; margin-bottom:6px;">Select Event</label>
          <select name="event_id" required style="width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-size:0.88rem;">
            <?php
              $v_ev_res = $conn->query("
                SELECT e.id, e.title, e.event_date, e.event_type, e.target_course,
                       c.name as club_name, c.code as club_code, c.program as club_program, c.category as club_category
                FROM events e
                LEFT JOIN clubs c ON c.id = e.club_id
                WHERE e.status IN ('Approved', 'Upcoming')
                ORDER BY e.event_date ASC
              ");
              $vol_grouped = [];
              if ($v_ev_res) {
                while ($vev = $v_ev_res->fetch_assoc()) {
                  $prog = trim($vev['club_program'] ?? '');
                  $targetCourse = trim($vev['target_course'] ?? '');
                  $evType = $vev['event_type'] ?? 'Club';
                  
                  if (!empty($prog) && !in_array($prog, ['General', 'All Programs', 'All Courses', 'Non-Academic'])) {
                    $groupName = $prog;
                  } elseif (!empty($targetCourse) && !in_array($targetCourse, ['All Courses', 'All Programs', 'All Organizations'])) {
                    $groupName = $targetCourse;
                  } elseif ($evType === 'Institutional' || ($vev['club_category'] ?? '') !== 'Academic') {
                    $groupName = 'Institutional & Campus-Wide';
                  } else {
                    $groupName = 'General & Co-Curricular';
                  }
                  
                  if (str_contains($groupName, 'Information Technology') || $groupName === 'BSIT' || ($vev['club_code'] ?? '') === 'ITS') {
                    $optGroup = '💻 BSIT — Information Technology';
                  } elseif (str_contains($groupName, 'Hospitality') || $groupName === 'BSHM' || ($vev['club_code'] ?? '') === 'TECHs') {
                    $optGroup = '🏨 BSHM — Hospitality Management';
                  } elseif (str_contains($groupName, 'Tourism') || $groupName === 'BSTM' || ($vev['club_code'] ?? '') === 'TTS') {
                    $optGroup = '✈️ BSTM — Tourism Management';
                  } elseif (str_contains($groupName, 'Accounting') || $groupName === 'BSAIS' || ($vev['club_code'] ?? '') === 'AISS') {
                    $optGroup = '📊 BSAIS — Accounting Info Systems';
                  } elseif (str_contains($groupName, 'Computer Engineering') || $groupName === 'BSCpE' || ($vev['club_code'] ?? '') === 'ACES' || ($vev['club_code'] ?? '') === 'ACADS') {
                    $optGroup = '⚙️ BSCpE — Computer Engineering';
                  } elseif (str_contains($groupName, 'Computer Science') || $groupName === 'BSCS' || ($vev['club_code'] ?? '') === 'CSSEC') {
                    $optGroup = '💻 CSSEC — Computer Science';
                  } elseif (str_contains($groupName, 'Criminology') || $groupName === 'BSCrim' || ($vev['club_code'] ?? '') === 'CJSU') {
                    $optGroup = '⚖️ BSCrim — Criminology';
                  } elseif (str_contains($groupName, 'Psychology') || $groupName === 'BSPsych' || ($vev['club_code'] ?? '') === 'PsychSoc') {
                    $optGroup = '🧠 BSPsych — Psychology';
                  } elseif (str_contains($groupName, 'Business') || $groupName === 'BSBA' || ($vev['club_code'] ?? '') === 'JMA' || ($vev['club_code'] ?? '') === 'JFINEX') {
                    $optGroup = '💼 BSBA — Business Administration';
                  } elseif (str_contains($groupName, 'Office') || $groupName === 'BSOA') {
                    $optGroup = '🗂️ BSOA — Office Administration';
                  } elseif (str_contains($groupName, 'Education') || str_contains($groupName, 'BSEd') || str_contains($groupName, 'BSElEd') || str_contains($groupName, 'TLE')) {
                    $optGroup = '📚 Education & Teacher Training';
                  } elseif ($groupName === 'Institutional & Campus-Wide') {
                    $optGroup = '🏛️ Institutional & Campus-Wide';
                  } else {
                    $optGroup = '🎓 ' . $groupName;
                  }
                  $vol_grouped[$optGroup][] = $vev;
                }
              }
              if (empty($vol_grouped)) {
                echo "<option value=''>No Active Events Found</option>";
              } else {
                foreach ($vol_grouped as $grpLabel => $evList) {
                  echo "<optgroup label='" . htmlspecialchars($grpLabel) . "'>";
                  foreach ($evList as $vev) {
                    echo "<option value='{$vev['id']}'>" . htmlspecialchars($vev['title']) . " (" . date('M d, Y', strtotime($vev['event_date'])) . ")</option>";
                  }
                  echo "</optgroup>";
                }
              }
            ?>
          </select>
        </div>

        <div class="form-group">
          <label style="display:block; font-size:0.78rem; font-weight:800; color:#475569; text-transform:uppercase; margin-bottom:6px;">Posting Title</label>
          <input type="text" name="title" required placeholder="e.g. Hackathon Stage & Network Crew" style="width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-size:0.88rem; box-sizing:border-box;"/>
        </div>

        <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
          <div class="form-group">
            <label style="display:block; font-size:0.78rem; font-weight:800; color:#475569; text-transform:uppercase; margin-bottom:6px;">Official Role Name</label>
            <input type="text" name="role_name" required placeholder="e.g. Technical Support Lead" style="width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-size:0.88rem; box-sizing:border-box;"/>
          </div>
          <div class="form-group">
            <label style="display:block; font-size:0.78rem; font-weight:800; color:#475569; text-transform:uppercase; margin-bottom:6px;">Service Hours</label>
            <input type="number" step="0.5" name="hours" value="4.0" required style="width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-size:0.88rem; box-sizing:border-box;"/>
          </div>
        </div>

        <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
          <div class="form-group">
            <label style="display:block; font-size:0.78rem; font-weight:800; color:#475569; text-transform:uppercase; margin-bottom:6px;">Slots Needed</label>
            <input type="number" name="slots" value="8" required style="width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-size:0.88rem; box-sizing:border-box;"/>
          </div>
          <div class="form-group">
            <label style="display:block; font-size:0.78rem; font-weight:800; color:#475569; text-transform:uppercase; margin-bottom:6px;">Target Academic Program</label>
            <input type="text" name="target_program" value="All" placeholder="e.g. BSIT, BSCS, BSIS or All" style="width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-size:0.88rem; box-sizing:border-box;"/>
          </div>
        </div>

        <div class="form-group">
          <label style="display:block; font-size:0.78rem; font-weight:800; color:#475569; text-transform:uppercase; margin-bottom:6px;">Duties &amp; Volunteer Responsibilities</label>
          <textarea name="description" rows="3" placeholder="Describe the tasks expected from student volunteers..." style="width:100%; padding:10px 12px; border:1.5px solid #cbd5e1; border-radius:10px; font-family:inherit; font-size:0.85rem; box-sizing:border-box;"></textarea>
        </div>

        <div style="display:flex; justify-content:flex-end; gap:10px; border-top:1px solid #e2e8f0; padding-top:16px;">
          <button type="button" class="vol-btn" style="background:#f1f5f9; color:#475569;" onclick="closeModal('createOpportunityModal')">Cancel</button>
          <button type="submit" class="vol-btn vol-btn-primary">
            <i class="fa-solid fa-plus-circle"></i> Propose Volunteer Role
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>


<script>
const sessRole = '<?= $sess_role ?>';
const csrfToken = '<?= csrf_token() ?>';
let currentReceiptData = null;
let currentVolTab = '<?= ($sess_role === 'student') ? 'opportunities' : (in_array($sess_role, ['ssc', 'admin']) ? 'verifiedRoster' : 'pending') ?>';

const pendingVolunteersData = <?= json_encode($adviser_pending_queue) ?>;
const verifiedVolunteersData = <?= json_encode($adviser_verified_list) ?>;
const adviserOrgName = <?= json_encode($adviser_club['name'] ?? '') ?>;

// Tab switcher
function switchVolTab(tab) {
  currentVolTab = tab;
  document.querySelectorAll('.vol-nav-tab').forEach(btn => btn.classList.remove('active'));
  
  const contentOpp = document.getElementById('tabContentOpportunities');
  const contentHist = document.getElementById('tabContentMyHistory');
  const contentPend = document.getElementById('tabContentPending');
  const contentRost = document.getElementById('tabContentVerifiedRoster');

  if (contentOpp) contentOpp.style.display = 'none';
  if (contentHist) contentHist.style.display = 'none';
  if (contentPend) contentPend.style.display = 'none';
  if (contentRost) contentRost.style.display = 'none';

  if (tab === 'opportunities') {
    const btn = document.getElementById('tabBtnOpportunities');
    if (btn) btn.classList.add('active');
    if (contentOpp) contentOpp.style.display = 'block';
  } else if (tab === 'myHistory') {
    const btn = document.getElementById('tabBtnMyHistory');
    if (btn) btn.classList.add('active');
    if (contentHist) contentHist.style.display = 'block';
  } else if (tab === 'pending') {
    const btn = document.getElementById('tabBtnPending');
    if (btn) btn.classList.add('active');
    if (contentPend) contentPend.style.display = 'block';
  } else if (tab === 'verifiedRoster') {
    const btn = document.getElementById('tabBtnVerifiedRoster');
    if (btn) btn.classList.add('active');
    if (contentRost) contentRost.style.display = 'block';
  }
}

// ── Academic Program Real-time Filter (SSC & Admin) ─────────────
let currentSelectedProgram = 'all';

function filterProg(progCode, btn) {
  currentSelectedProgram = progCode;
  
  // Highlight pills
  document.querySelectorAll('.prog-filter-pill').forEach(b => b.classList.remove('active'));
  const targetPill = document.getElementById('progPill_' + progCode);
  if (targetPill) {
    targetPill.classList.add('active');
  } else if (btn) {
    btn.classList.add('active');
  }

  applyVerifiedTableFilters();
}

function handleVerifiedSearch(val) {
  const clearBtn = document.getElementById('clearVerifiedSearchBtn');
  if (clearBtn) clearBtn.style.display = val.trim() ? 'flex' : 'none';
  applyVerifiedTableFilters();
}

function clearVerifiedSearch() {
  const input = document.getElementById('verifiedSearchInput');
  if (input) input.value = '';
  const clearBtn = document.getElementById('clearVerifiedSearchBtn');
  if (clearBtn) clearBtn.style.display = 'none';
  applyVerifiedTableFilters();
}

function applyVerifiedTableFilters() {
  const searchInput = document.getElementById('verifiedSearchInput');
  const query = searchInput ? searchInput.value.toLowerCase().trim() : '';
  const rows = document.querySelectorAll('.verified-vol-row');
  let visibleCount = 0;

  rows.forEach(row => {
    const rowProg = row.getAttribute('data-program') || '';
    const rowSearch = row.getAttribute('data-search') || '';

    const matchesProg = (currentSelectedProgram === 'all' || rowProg === currentSelectedProgram);
    const matchesSearch = !query || rowSearch.includes(query);

    if (matchesProg && matchesSearch) {
      row.style.display = '';
      visibleCount++;
    } else {
      row.style.display = 'none';
    }
  });

  const emptyMsg = document.getElementById('noVerifiedRowsMsg');
  if (emptyMsg) {
    emptyMsg.style.display = (visibleCount === 0) ? 'block' : 'none';
  }
}

// ── Export Dropdown Toggle ──────────────────────────────────────
function toggleExportMenu(menuId) {
  const menu = document.getElementById(menuId);
  if (!menu) return;
  const isShown = menu.classList.contains('show');
  document.querySelectorAll('.export-dropdown-menu').forEach(m => m.classList.remove('show'));
  if (!isShown) {
    menu.classList.add('show');
  }
}

document.addEventListener('click', function(e) {
  if (!e.target.closest('.btn-export-group')) {
    document.querySelectorAll('.export-dropdown-menu').forEach(m => m.classList.remove('show'));
  }
});

// ── Multi-Format Volunteer Exports (PDF, Excel, CSV, Print) ────
function getActiveVolunteerDataset() {
  if (currentVolTab === 'verifiedRoster') {
    return {
      type: 'verified',
      title: 'Official Verified Volunteers Roster by Academic Program',
      data: verifiedVolunteersData
    };
  } else {
    return {
      type: 'pending',
      title: 'Student Volunteer Applications & Queue',
      data: pendingVolunteersData.length ? pendingVolunteersData : verifiedVolunteersData
    };
  }
}

function exportVolunteerPDF() {
  const datasetInfo = getActiveVolunteerDataset();
  const dataset = datasetInfo.data;

  if (!dataset || !dataset.length) {
    alert('No volunteer records available to export.');
    return;
  }

  const { jsPDF } = window.jspdf || {};
  if (!jsPDF) {
    alert('PDF generator is initializing. Please try again in a few moments.');
    return;
  }

  const doc = new jsPDF({ unit: 'mm', format: 'a4', orientation: 'landscape' });
  const pageWidth = doc.internal.pageSize.getWidth();
  const pageHeight = doc.internal.pageSize.getHeight();

  // BCP Navy Banner
  doc.setFillColor(30, 58, 138); // #1e3a8a
  doc.rect(0, 0, pageWidth, 22, 'F');

  doc.setFont('helvetica', 'bold');
  doc.setFontSize(13);
  doc.setTextColor(255, 255, 255);
  doc.text('BESTLINK COLLEGE OF THE PHILIPPINES', 14, 10);

  doc.setFont('helvetica', 'normal');
  doc.setFontSize(8.5);
  doc.setTextColor(226, 232, 240);
  doc.text('Office of Student Affairs & Supreme Student Council — Volunteer Hours & Community Service Record', 14, 16);

  // Subheader
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(11);
  doc.setTextColor(15, 23, 42);
  const scopeLabel = (sessRole === 'ssc' || sessRole === 'admin') ? 'CAMPUS-WIDE INSTITUTIONAL OVERSIGHT' : (adviserOrgName ? adviserOrgName.toUpperCase() : 'ORGANIZATION OVERSIGHT');
  doc.text(`OFFICIAL VOLUNTEER REPORT — ${datasetInfo.title.toUpperCase()}`, 14, 29);

  doc.setFont('helvetica', 'normal');
  doc.setFontSize(8);
  doc.setTextColor(100, 116, 139);
  const nowStr = new Date().toLocaleString();
  doc.text(`Scope: ${scopeLabel}  |  Generated: ${nowStr}  |  Total Records: ${dataset.length}`, 14, 34);

  const isVerified = (datasetInfo.type === 'verified');
  const tableHeaders = isVerified
    ? [['#', 'Student Volunteer', 'Academic Program', 'Host Organization', 'Campus Event & Role', 'Credited Hours', 'Approved By (Adviser)', 'Verified Date', 'Status']]
    : [['#', 'Student Volunteer', 'Course & ID', 'Host Organization', 'Campus Event', 'Volunteer Role', 'Hours', 'Date Submitted', 'Status']];

  const tableRows = dataset.map((d, i) => [
    i + 1,
    (d.student_name || 'N/A') + (d.student_number ? '\nID: ' + d.student_number : ''),
    (d.program_code ? `[${d.program_code}]\n` : '') + (d.course || 'General Program'),
    (d.club_name || 'BCP') + (d.club_code ? ` (${d.club_code})` : ''),
    (d.event_title || 'N/A') + '\nRole: ' + (d.volunteer_role || 'Volunteer'),
    parseFloat(d.hours || 0).toFixed(1) + 'h',
    isVerified ? (d.adviser_display_name || 'Faculty Adviser') : (d.created_at ? d.created_at.slice(0, 10) : 'N/A'),
    isVerified ? (d.verified_at ? d.verified_at.slice(0, 10) : 'Verified') : (d.status || 'Pending'),
    d.status || (isVerified ? 'Approved' : 'Pending Verification')
  ]);

  doc.autoTable({
    head: tableHeaders,
    body: tableRows,
    startY: 37,
    theme: 'striped',
    styles: {
      fontSize: 8,
      cellPadding: 2.5,
      overflow: 'linebreak',
      valign: 'middle'
    },
    headStyles: {
      fillColor: [30, 58, 138],
      textColor: [255, 255, 255],
      fontStyle: 'bold'
    },
    alternateRowStyles: {
      fillColor: [248, 250, 252]
    },
    didDrawPage: function(pData) {
      doc.setFontSize(8);
      doc.setTextColor(148, 163, 184);
      doc.text(`Page ${pData.pageNumber}`, pageWidth - 20, pageHeight - 8);
      doc.text(`BCP Volunteer Services Accreditation Record [Official Document]`, 14, pageHeight - 8);
    }
  });

  const ts = new Date().toISOString().slice(0, 10);
  const filePrefix = isVerified ? 'BCP_Verified_Volunteers' : 'BCP_Volunteer_Applications';
  doc.save(`${filePrefix}_${sessRole}_${ts}.pdf`);
}

function exportVolunteerExcel() {
  const datasetInfo = getActiveVolunteerDataset();
  window.location.href = `../shared/volunteer_actions.php?action=export_volunteers_excel&type=${datasetInfo.type}`;
}

function exportVolunteerCSV() {
  const datasetInfo = getActiveVolunteerDataset();
  window.location.href = `../shared/volunteer_actions.php?action=export_volunteers_csv&type=${datasetInfo.type}`;
}

function printVolunteerReport() {
  const datasetInfo = getActiveVolunteerDataset();
  const dataset = datasetInfo.data;

  if (!dataset || !dataset.length) {
    alert('No volunteer records available to print.');
    return;
  }

  const isVerified = (datasetInfo.type === 'verified');
  const printWin = window.open('', '_blank', 'width=1000,height=750');
  let rowsHtml = '';
  dataset.forEach((d, i) => {
    rowsHtml += `
      <tr>
        <td style="text-align:center;">${i + 1}</td>
        <td><strong>${d.student_name}</strong><br><small style="color:#64748b;">ID: ${d.student_number || 'N/A'}</small></td>
        <td><strong>${d.program_code ? '[' + d.program_code + '] ' : ''}</strong>${d.course || 'General Program'}</td>
        <td>${d.club_name} (${d.club_code})</td>
        <td><strong>${d.volunteer_role}</strong><br><small style="color:#64748b;">${d.event_title}</small></td>
        <td style="text-align:center; font-weight:bold; color:#15803d;">${parseFloat(d.hours || 0).toFixed(1)}h</td>
        <td>${d.adviser_display_name || 'Faculty Adviser'}</td>
        <td style="text-align:center;">${isVerified ? (d.verified_at ? d.verified_at.slice(0, 10) : 'Verified') : (d.created_at ? d.created_at.slice(0, 10) : 'N/A')}</td>
        <td style="text-align:center;">${d.status}</td>
      </tr>
    `;
  });

  printWin.document.write(`
    <!DOCTYPE html>
    <html>
    <head>
      <title>Bestlink College of the Philippines — Volunteer Records</title>
      <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; margin: 25px; color: #0f172a; }
        .hdr { border-bottom: 2px solid #1e3a8a; padding-bottom: 12px; margin-bottom: 16px; }
        .hdr h1 { margin: 0; font-size: 18px; color: #1e3a8a; }
        .hdr p { margin: 3px 0 0; font-size: 12px; color: #64748b; }
        table { width: 100%; border-collapse: collapse; font-size: 11.5px; margin-top: 10px; }
        th { background: #1e3a8a; color: #fff; padding: 8px 10px; text-align: left; font-size: 11px; }
        td { padding: 8px 10px; border-bottom: 1px solid #e2e8f0; }
        tr:nth-child(even) { background: #f8fafc; }
        .ftr { margin-top: 24px; font-size: 11px; color: #94a3b8; display: flex; justify-content: space-between; border-top: 1px solid #e2e8f0; padding-top: 8px; }
        @media print { body { margin: 0; } }
      </style>
    </head>
    <body>
      <div class="hdr">
        <h1>BESTLINK COLLEGE OF THE PHILIPPINES</h1>
        <p>Office of Student Affairs &bull; Supreme Student Council &bull; Co-Curricular Student Development</p>
        <p style="margin-top:6px; font-weight:bold; color:#0f172a; font-size:13px;">${datasetInfo.title.toUpperCase()}</p>
        <p>Export Scope: ${sessRole === 'ssc' || sessRole === 'admin' ? 'Campus-Wide Council Oversight' : 'Organization Scoped'} &bull; Printed: ${new Date().toLocaleString()} &bull; Total Records: ${dataset.length}</p>
      </div>
      <table>
        <thead>
          <tr>
            <th style="width:35px; text-align:center;">#</th>
            <th>Student Volunteer</th>
            <th>Academic Program</th>
            <th>Organization</th>
            <th>Event &bull; Role</th>
            <th style="text-align:center;">Hours</th>
            <th>Approved By (Adviser)</th>
            <th style="text-align:center;">Date</th>
            <th style="text-align:center;">Status</th>
          </tr>
        </thead>
        <tbody>
          ${rowsHtml}
        </tbody>
      </table>
      <div class="ftr">
        <span>Confidential Co-Curricular Volunteer Accreditation Record</span>
        <span>Bestlink College of the Philippines</span>
      </div>
    </body>
    </html>
  `);
  printWin.document.close();
  printWin.focus();
  setTimeout(() => { printWin.print(); }, 400);
}

// Organization Directory Style Filtering Logic
let currentVolCat = 'all';

function filterCat(cat, btn) {
  currentVolCat = cat;
  document.querySelectorAll('.cat-filter-pill').forEach(b => b.classList.remove('active'));
  if (btn) btn.classList.add('active');
  applyVolFilters();
}

function handleVolSearch(val) {
  const clearBtn = document.getElementById('clearVolSearchBtn');
  if (clearBtn) clearBtn.style.display = val.trim() ? 'flex' : 'none';
  applyVolFilters();
}

function clearVolSearch() {
  const input = document.getElementById('volSearchInput');
  if (input) input.value = '';
  const clearBtn = document.getElementById('clearVolSearchBtn');
  if (clearBtn) clearBtn.style.display = 'none';
  applyVolFilters();
}

function resetAllVolFilters() {
  const input = document.getElementById('volSearchInput');
  if (input) input.value = '';
  const clearBtn = document.getElementById('clearVolSearchBtn');
  if (clearBtn) clearBtn.style.display = 'none';
  const allBtn = document.querySelector('.cat-filter-pill[data-cat="all"]');
  filterCat('all', allBtn);
}

function applyVolFilters() {
  const query = (document.getElementById('volSearchInput')?.value || '').toLowerCase().trim();
  const cards = document.querySelectorAll('.vol-opp-card');
  let totalVisibleCards = 0;

  cards.forEach(card => {
    const searchBlob = card.getAttribute('data-search') || '';
    const cardCategory = card.getAttribute('data-category') || '';
    const isEligible = card.getAttribute('data-eligible') === '1';

    let matchesSearch = !query || searchBlob.includes(query);
    let matchesCategory = true;

    if (currentVolCat === 'eligible') {
      matchesCategory = isEligible;
    } else if (currentVolCat !== 'all') {
      matchesCategory = (cardCategory === currentVolCat);
    }

    if (matchesSearch && matchesCategory) {
      card.style.display = 'flex';
      totalVisibleCards++;
    } else {
      card.style.display = 'none';
    }
  });

  const noRes = document.getElementById('volNoResults');
  if (noRes) {
    noRes.style.display = (totalVisibleCards === 0) ? 'block' : 'none';
  }

  const countElem = document.getElementById('volCardsCount');
  if (countElem) {
    countElem.textContent = totalVisibleCards;
  }
}

function filterVolunteerCards() {
  applyVolFilters();
}

// Open Student Service Log & Certificates Modal
function openMyServiceLogModal() {
  const modal = document.getElementById('myServiceLogModal');
  if (modal) {
    modal.classList.add('active');
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
  }
}

// Open Student Application Modal
function openApplyVolunteerModal(oppId, roleName, eventTitle, clubName, clubCode, hours) {
  document.getElementById('applyOppId').value = oppId;
  document.getElementById('applyEventTitle').textContent = eventTitle;
  document.getElementById('applyOrgName').textContent = `${clubName} (${clubCode})`;
  document.getElementById('applyRoleName').textContent = roleName;
  document.getElementById('applyHours').textContent = `+${parseFloat(hours).toFixed(1)} Hours Credit`;

  const modal = document.getElementById('applyVolunteerModal');
  if (modal) {
    modal.classList.add('active');
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
  }
}

// Submit Volunteer Application (Student)
async function submitVolunteerApplication(e) {
  e.preventDefault();
  const btn = document.getElementById('applySubmitBtn');
  if (btn) {
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Submitting...';
  }

  const form = document.getElementById('applyVolunteerForm');
  const fd = new FormData(form);
  fd.append('csrf_token', csrfToken);

  try {
    const res = await fetch('../shared/volunteer_actions.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.success) {
      alert(data.message);
      window.location.reload();
    } else {
      alert(data.message || 'Error submitting application.');
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Submit Volunteer Application';
      }
    }
  } catch (err) {
    alert('Network error submitting volunteer application.');
    if (btn) {
      btn.disabled = false;
      btn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Submit Volunteer Application';
    }
  }
}

// Open Adviser Verification Modal
function openVerifyModal(logId, studentName, roleName, eventTitle, hours) {
  document.getElementById('verifyLogId').value = logId;
  document.getElementById('verifyStudentName').textContent = studentName;
  document.getElementById('verifyEventRole').textContent = `${roleName} • ${eventTitle}`;
  document.getElementById('verifyHoursInput').value = parseFloat(hours).toFixed(1);

  const modal = document.getElementById('verifyVolunteerModal');
  if (modal) {
    modal.classList.add('active');
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
  }
}

// Submit Adviser Verification
async function submitAdviserVerification(e) {
  e.preventDefault();
  const btn = document.getElementById('verifySubmitBtn');
  if (btn) {
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Verifying...';
  }

  const form = document.getElementById('verifyVolunteerForm');
  const fd = new FormData(form);
  fd.append('csrf_token', csrfToken);

  try {
    const res = await fetch('../shared/volunteer_actions.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.success) {
      alert(data.message);
      window.location.reload();
    } else {
      alert(data.message || 'Error verifying volunteer role.');
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-stamp"></i> Officially Verify &amp; Credit Hours';
      }
    }
  } catch (err) {
    alert('Network error during verification.');
    if (btn) {
      btn.disabled = false;
      btn.innerHTML = '<i class="fa-solid fa-stamp"></i> Officially Verify &amp; Credit Hours';
    }
  }
}

// Reject Volunteer Application (Adviser)
async function rejectVolunteerApplication(logId, studentName) {
  const reason = prompt(`Please enter reason for rejecting ${studentName}'s volunteer application:`, 'Role filled or program mismatch');
  if (reason === null) return;

  const fd = new FormData();
  fd.append('action', 'verify_volunteer');
  fd.append('log_id', logId);
  fd.append('decision', 'Rejected');
  fd.append('verification_notes', reason);
  fd.append('csrf_token', csrfToken);

  try {
    const res = await fetch('../shared/volunteer_actions.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.success) {
      alert('Application marked as rejected.');
      window.location.reload();
    } else {
      alert(data.message || 'Error processing rejection.');
    }
  } catch (err) {
    alert('Network error.');
  }
}

// View Official Volunteer Certificate & Verification Receipt
async function viewVolunteerReceipt(logId) {
  const modal = document.getElementById('volunteerReceiptModal');
  if (modal) {
    document.getElementById('volunteerReceiptBody').innerHTML = `
      <div style="text-align:center; padding:35px 20px; color:#64748b;">
        <i class="fa-solid fa-spinner fa-spin" style="font-size:1.8rem; color:#2563eb; margin-bottom:12px; display:block;"></i>
        Retrieving official volunteer certificate & verification...
      </div>
    `;
    modal.classList.add('active');
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
  }

  try {
    const res = await fetch(`../shared/volunteer_actions.php?action=get_receipt&log_id=${encodeURIComponent(logId)}`);
    const data = await res.json();
    if (data.success && data.receipt) {
      currentReceiptData = data.receipt;
      renderVolunteerReceipt(data.receipt);
    } else {
      alert(data.message || 'Unable to retrieve volunteer certificate.');
      closeModal('volunteerReceiptModal');
    }
  } catch (err) {
    alert('Network error retrieving receipt.');
    closeModal('volunteerReceiptModal');
  }
}

function renderVolunteerReceipt(r) {
  document.getElementById('volunteerReceiptBody').innerHTML = `
    <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px; background:#f8fafc; border-radius:12px; padding:16px 20px; border:1px solid #e2e8f0; margin-bottom:18px; font-size:0.82rem;">
      <div>
        <div style="color:#64748b; font-size:0.72rem; text-transform:uppercase; font-weight:700;">Student Volunteer</div>
        <div style="font-weight:900; color:#0f172a; font-size:1rem; margin-top:2px;">${r.student_name}</div>
        <div style="color:#334155; font-weight:600; margin-top:2px;">ID: ${r.student_number}</div>
        <div style="color:#475569; font-size:0.78rem; margin-top:2px;">${r.course} &bull; ${r.year_level}</div>
      </div>
      <div>
        <div style="color:#64748b; font-size:0.72rem; text-transform:uppercase; font-weight:700;">Verification Reference</div>
        <div style="font-weight:800; color:#2563eb; font-size:0.92rem; margin-top:2px; font-family:monospace;">${r.reference_no}</div>
        <div style="color:#334155; font-weight:600; margin-top:2px;"><i class="fa-solid fa-stamp" style="color:#16a34a;"></i> Verified: ${r.verified_at}</div>
        <div style="color:#475569; font-size:0.78rem; margin-top:2px;">${r.org_name} (${r.org_code})</div>
      </div>
    </div>

    <!-- Credited Service Box -->
    <div style="border:1.5px solid #bfdbfe; background:#eff6ff; border-radius:12px; padding:16px 20px; margin-bottom:18px; display:flex; justify-content:space-between; align-items:center;">
      <div>
        <div style="font-size:0.75rem; font-weight:800; color:#1d4ed8; text-transform:uppercase; letter-spacing:0.5px;">Accredited Event Role</div>
        <div style="font-size:1.15rem; font-weight:900; color:#0f172a; margin-top:2px;">${r.volunteer_role}</div>
        <div style="font-size:0.82rem; color:#475569; margin-top:3px;"><i class="fa-solid fa-calendar-check" style="color:#2563eb;"></i> ${r.event_title} &bull; ${r.venue}</div>
      </div>
      <div style="text-align:right;">
        <span style="font-size:1.8rem; font-weight:900; color:#1d4ed8; line-height:1;">+${r.hours}</span>
        <div style="font-size:0.75rem; font-weight:800; color:#1d4ed8; text-transform:uppercase;">Volunteer Hours</div>
      </div>
    </div>

    <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:10px; padding:12px 16px; margin-bottom:18px; font-size:0.82rem;">
      <span style="font-weight:800; color:#475569; font-size:0.72rem; text-transform:uppercase;">Adviser Endorsement Remarks</span>
      <div style="color:#1e293b; margin-top:4px; font-style:italic;">"${r.verification_notes}"</div>
      <div style="font-size:0.75rem; color:#64748b; margin-top:6px; font-weight:600;">Signed by: <strong>${r.verified_by_name}</strong></div>
    </div>

    <!-- SHA-256 Cryptographic Audit Seal -->
    <div style="background:#f8fafc; border:1px dashed #cbd5e1; border-radius:10px; padding:10px 14px;">
      <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
        <span style="font-size:0.7rem; font-weight:800; color:#475569; text-transform:uppercase; letter-spacing:0.5px;">
          <i class="fa-solid fa-fingerprint" style="color:#2563eb;"></i> Verification Seal (SHA-256)
        </span>
        <span style="font-size:0.68rem; color:#1d4ed8; font-weight:800;">OFFICIAL &amp; CERTIFIED</span>
      </div>
      <div style="font-family:monospace; font-size:0.7rem; color:#334155; word-break:break-all; background:#ffffff; padding:5px 8px; border-radius:4px; border:1px solid #e2e8f0;">
        ${r.audit_hash}
      </div>
    </div>
  `;
}

// Print Volunteer Certificate
function printVolunteerReceipt() {
  if (!currentReceiptData) return;
  const r = currentReceiptData;
  const printWin = window.open('', '_blank', 'width=850,height=800');
  if (!printWin) {
    window.print();
    return;
  }

  printWin.document.write(`
    <!DOCTYPE html>
    <html>
    <head>
      <title>Official Volunteer Certificate - ${r.reference_no}</title>
      <meta charset="utf-8"/>
      <style>
        @page { size: portrait; margin: 15mm; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; color: #0f172a; margin: 0; padding: 20px; line-height: 1.4; }
        .cert-card { border: 2.5px solid #1e3a8a; border-radius: 12px; padding: 28px; position: relative; max-width: 720px; margin: 0 auto; }
        .header { text-align: center; border-bottom: 2px dashed #94a3b8; padding-bottom: 16px; margin-bottom: 20px; }
        .inst-title { font-size: 16px; font-weight: 900; letter-spacing: 0.5px; color: #1e3a8a; margin: 0; }
        .inst-sub { font-size: 11px; color: #475569; margin: 3px 0 0 0; }
        .badge { display: inline-block; background: #ecfdf5; border: 1.5px solid #059669; color: #065f46; font-size: 12px; font-weight: 800; padding: 5px 16px; border-radius: 20px; margin-top: 10px; }
        .meta-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px 16px; margin-bottom: 18px; font-size: 12px; }
        .highlight-box { border: 2px solid #86efac; background: #f0fdf4; border-radius: 10px; padding: 16px 20px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; }
        .signatures { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 40px; text-align: center; }
        .sign-line { border-top: 1.5px solid #0f172a; padding-top: 6px; font-size: 11.5px; font-weight: 700; margin-top: 45px; }
      </style>
    </head>
    <body>
      <div class="cert-card">
        <div class="header">
          <div class="inst-title">BESTLINK COLLEGE OF THE PHILIPPINES</div>
          <div class="inst-sub">Office of Student Affairs &amp; Services &bull; Student Supreme Council</div>
          <div class="inst-sub" style="font-weight:700; color:#1e3a8a; margin-top:2px;">CO-CURRICULAR VOLUNTEER SERVICE ACCREDITATION</div>
          <div class="badge">&#10004; CERTIFICATE OF VOLUNTEER SERVICE HOURS</div>
        </div>

        <div class="meta-grid">
          <div>
            <div style="font-size:10px; text-transform:uppercase; font-weight:700; color:#64748b;">Accredited Student Volunteer</div>
            <div style="font-size:14px; font-weight:900; color:#0f172a; margin-top:2px;">${r.student_name}</div>
            <div style="color:#334155; margin-top:2px;">Student ID: <strong>${r.student_number}</strong></div>
            <div style="color:#64748b; font-size:11px; margin-top:2px;">${r.course} &bull; ${r.year_level}</div>
          </div>
          <div>
            <div style="font-size:10px; text-transform:uppercase; font-weight:700; color:#64748b;">Certificate Reference</div>
            <div style="font-size:13px; font-weight:800; color:#1e3a8a; font-family:monospace; margin-top:2px;">${r.reference_no}</div>
            <div style="color:#334155; margin-top:2px;">Verified Date: <strong>${r.verified_at}</strong></div>
            <div style="color:#64748b; font-size:11px; margin-top:2px;">${r.org_name} (${r.org_code})</div>
          </div>
        </div>

        <div class="highlight-box">
          <div>
            <div style="font-size:11px; font-weight:800; color:#166534; text-transform:uppercase;">Accredited Event Role</div>
            <div style="font-size:16px; font-weight:900; color:#0f172a; margin-top:2px;">${r.volunteer_role}</div>
            <div style="font-size:12px; color:#475569; margin-top:3px;">Event: ${r.event_title} &bull; Venue: ${r.venue}</div>
          </div>
          <div style="text-align:right;">
            <div style="font-size:24px; font-weight:900; color:#15803d; line-height:1;">+${r.hours}</div>
            <div style="font-size:10px; font-weight:800; color:#166534; text-transform:uppercase;">Service Hours</div>
          </div>
        </div>

        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:12px 14px; font-size:11.5px; margin-bottom:18px;">
          <strong>Adviser Certification:</strong> "${r.verification_notes}"
        </div>

        <div style="background:#f8fafc; border:1px dashed #cbd5e1; border-radius:6px; padding:8px 12px; font-size:10px; font-family:monospace; color:#475569; word-break:break-all;">
          <strong>Cryptographic Audit Hash:</strong> ${r.audit_hash}
        </div>

        <div class="signatures">
          <div>
            <div class="sign-line">${r.verified_by_name}</div>
            <span style="font-size:10.5px; color:#64748b;">Faculty Organization Adviser</span>
          </div>
          <div>
            <div class="sign-line">Office of Student Affairs &amp; Services</div>
            <span style="font-size:10.5px; color:#64748b;">Institutional Student Development</span>
          </div>
        </div>
      </div>
    </body>
    </html>
  `);
  printWin.document.close();
  printWin.focus();
  setTimeout(() => {
    printWin.print();
  }, 400);
}

// Open Create Opportunity Modal
function openCreateOpportunityModal() {
  const modal = document.getElementById('createOpportunityModal');
  if (modal) {
    modal.classList.add('active');
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
  }
}

// Submit Create Opportunity (Adviser / Admin)
async function submitCreateOpportunity(e) {
  e.preventDefault();
  const form = document.getElementById('createOpportunityForm');
  const fd = new FormData(form);
  fd.append('csrf_token', csrfToken);

  try {
    const res = await fetch('../shared/volunteer_actions.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.success) {
      alert(data.message);
      window.location.reload();
    } else {
      alert(data.message || 'Error posting volunteer role.');
    }
  } catch (err) {
    alert('Network error posting opportunity.');
  }
}

function closeModal(id) {
  const el = document.getElementById(id);
  if (el) {
    el.classList.remove('active', 'open');
    el.style.display = 'none';
    const anyModalOpen = Array.from(document.querySelectorAll('.modal-overlay')).some(m => m.style.display === 'flex' || m.classList.contains('active'));
    if (!anyModalOpen) {
      document.body.style.overflow = '';
    }
  }
}
</script>
<script src="../js/dashboard.js?v=<?= @filemtime(__DIR__ . '/../js/dashboard.js') ?: '20261111' ?>"></script>
</body>
</html>
