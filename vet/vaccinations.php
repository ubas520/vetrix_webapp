<?php
require_once "../config/database.php";
require_once "../includes/functions.php";
require_role("veterinarian");
require_once __DIR__.'/../includes/vaccination_save.php';
ensure_vaccination_completion_schema($conn);
ensure_review_workflow_schema($conn);
$uid=(int)current_user_id();
$vetName=(string)($_SESSION['full_name']??'Veterinarian');
require_once '../includes/vaccination_save.php';
$vaccineError = '';
$vaccineDraft = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_fail();
    $action = $_POST['action'] ?? 'save_vaccine';
    try {
        if ($action === 'send_owner_notification') {
            $vaccinationId = (int)($_POST['vaccination_id'] ?? 0);
            $stmt = $conn->prepare("SELECT v.vaccine_name,v.next_due_date,v.completed_by_record_id,p.name pet_name,p.owner_id FROM vaccinations v JOIN pets p ON v.pet_id=p.id WHERE v.id=? LIMIT 1");
            if (!$stmt || !$stmt->bind_param('i', $vaccinationId) || !$stmt->execute()) throw new RuntimeException('Could not load vaccination.');
            $row = $stmt->get_result()->fetch_assoc();
            if (!$row) throw new InvalidArgumentException('Vaccination record not found.');
            if ($row['completed_by_record_id']) throw new InvalidArgumentException('This follow-up is already completed.');
            if (!$row['next_due_date']) throw new InvalidArgumentException('This vaccination has no follow-up date.');
            $limit = $conn->prepare("SELECT COUNT(*) c FROM audit_logs WHERE entity_type='vaccination' AND entity_id=? AND action IN ('Sent vaccination reminder','Sent vaccination follow-up notification') AND created_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)");
            if (!$limit || !$limit->bind_param('i', $vaccinationId) || !$limit->execute()) throw new RuntimeException('Could not check reminder history.');
            if ((int)$limit->get_result()->fetch_assoc()['c'] > 0) throw new InvalidArgumentException('A reminder was already created for this vaccination within the last 24 hours.');
            $due = date('M d, Y', strtotime($row['next_due_date']));
            $notification = notify_user($conn,(int)$row['owner_id'],'Vaccination follow-up needed',$row['pet_name'].' needs owner follow-up for '.$row['vaccine_name'].'. Due date: '.$due.'. Sent by '.$vetName.'.','vaccine',null);
            if (!$notification) throw new RuntimeException('Could not create owner notification.');
            log_action($conn,'Sent vaccination follow-up notification','vaccination',$vaccinationId,'Sent by '.$vetName.'.');
            flash('success','Owner notification created.');
        } elseif ($action === 'save_vaccine') {
            $vaccinationId = save_vaccination($conn, $_POST, $uid);
            log_action($conn,'Veterinarian added vaccination','vaccination',$vaccinationId,'Administered by '.$vetName.'.');
            flash('success',"Vaccination saved. Confirmation added to the client's in-app notifications.");
        } else {
            throw new InvalidArgumentException('Unknown vaccination action.');
        }
        redirect_to('vet/vaccinations.php'.($action==='save_vaccine'?'?view=history&vaccination_id='.$vaccinationId:'?view=upcoming'));
    } catch (InvalidArgumentException $error) {
        $vaccineError = $error->getMessage();
    } catch (Throwable $error) {
        error_log('Vaccination action failed: '.$error->getMessage());
        $vaccineError = 'The vaccination action could not be completed. Please try again.';
    }
    if ($action === 'save_vaccine') {
        foreach (['pet_id','vaccine_name','date_given','next_due_date','remarks'] as $key) $vaccineDraft[$key] = is_scalar($_POST[$key] ?? '') ? (string)($_POST[$key] ?? '') : '';
    }
}
$vaccine_search = trim($_GET['q'] ?? '');
$vaccine_filter = $_GET['filter'] ?? 'all';
$pet_filter = (int)($_GET['pet_id'] ?? 0);
$vaccine_sort = $_GET['sort'] ?? 'default';
if(!in_array($vaccine_sort,['default','az','za'],true)) $vaccine_sort='default';
if(!in_array($vaccine_filter,['all','due_soon','overdue','scheduled'],true)) $vaccine_filter='all';
[$page,$perPage,$offset]=pagination_values(6,24,[6,12,18,24,'full']);
$vaccinationView=($_GET['view']??(isset($_GET['vaccination_id'])?'history':'upcoming'))==='history'?'history':'upcoming';
$conditions=[];
if($vaccinationView==='upcoming')$conditions[]="v.completed_by_record_id IS NULL AND v.next_due_date IS NOT NULL";
if($vaccinationView==='history')$vaccine_filter='all';
$selectedVaccination=filter_var($_GET['vaccination_id']??0,FILTER_VALIDATE_INT)?:0;
if($selectedVaccination>0)$conditions[]='v.id='.$selectedVaccination;
if ($vaccine_search !== '') { $safeVaccineSearch = $conn->real_escape_string($vaccine_search); $conditions[]="(p.name LIKE '%$safeVaccineSearch%' OR v.vaccine_name LIKE '%$safeVaccineSearch%' OR v.administered_by LIKE '%$safeVaccineSearch%' OR v.remarks LIKE '%$safeVaccineSearch%')"; }
if($pet_filter>0) $conditions[]="v.pet_id=$pet_filter";
if($vaccine_filter==='due_soon') $conditions[]="v.completed_by_record_id IS NULL AND v.next_due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 60 DAY)";
if($vaccine_filter==='overdue') $conditions[]="v.completed_by_record_id IS NULL AND v.next_due_date < CURDATE()";
if($vaccine_filter==='scheduled') $conditions[]="(v.completed_by_record_id IS NULL AND v.next_due_date IS NULL OR v.completed_by_record_id IS NULL AND v.next_due_date >= DATE_ADD(CURDATE(), INTERVAL 61 DAY))";
$vaccine_where=$conditions?'WHERE '.implode(' AND ',$conditions):'';
$vaccineOrder=$vaccine_sort==='az'?'v.vaccine_name ASC, v.id DESC':($vaccine_sort==='za'?'v.vaccine_name DESC, v.id DESC':'v.completed_by_record_id IS NOT NULL, next_due_date IS NULL, next_due_date ASC, v.id DESC');
if($vaccinationView==='history' && $vaccine_sort==='default')$vaccineOrder='v.date_given DESC,v.id DESC';
$vaccineSummary = $conn->query("SELECT COUNT(*) total_vaccines, SUM(completed_by_record_id IS NULL AND next_due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 60 DAY)) due_soon, SUM(completed_by_record_id IS NULL AND next_due_date < CURDATE()) overdue, COUNT(DISTINCT pet_id) pets_vaccinated FROM vaccinations")->fetch_assoc();
$filterCounts=['all'=>(int)($vaccineSummary['total_vaccines']??0),'due_soon'=>(int)($vaccineSummary['due_soon']??0),'overdue'=>(int)($vaccineSummary['overdue']??0),'scheduled'=>(int)$conn->query("SELECT COUNT(*) c FROM vaccinations WHERE completed_by_record_id IS NULL AND next_due_date >= DATE_ADD(CURDATE(), INTERVAL 61 DAY)")->fetch_assoc()['c']];
$filterCounts['all']=$filterCounts['due_soon']+$filterCounts['overdue']+$filterCounts['scheduled'];
$totalFiltered=(int)$conn->query("SELECT COUNT(*) c FROM vaccinations v JOIN pets p ON v.pet_id=p.id $vaccine_where")->fetch_assoc()['c'];
$title="Vaccinations"; include "../includes/header.php"; include "../includes/navbar.php";
?>
<div class="layout"><?php include "../includes/vet_sidebar.php"; ?>
<main class="content vet-vaccinations-page" id="mainContent">
    <header class="page-heading"><div><span class="eyebrow">Preventive care</span><h1>Vaccinations</h1></div><div style="display:flex;flex-wrap:wrap;gap:10px"><a class="button-secondary" href="<?=app_url('vet/calendar.php')?>"><?=ui_icon('calendar')?>Calendar</a><button class="button-primary" type="button" id="vaccineFormToggle" aria-controls="vaccineFormPanel" aria-expanded="false"><?=ui_icon('plus')?>Add vaccine <span aria-hidden="true" id="vaccineFormChevron">&#9662;</span></button></div></header>
    <style>
    body.enterprise-ui[data-user-role="veterinarian"] #mainContent.vet-vaccinations-page .vet-vaccine-layout{display:grid!important;grid-template-columns:minmax(0,1fr)!important;height:auto!important;min-height:0!important;max-height:none!important;align-items:start!important}
    body.enterprise-ui[data-user-role="veterinarian"] #mainContent.vet-vaccinations-page #vaccineFormPanel[hidden]{display:none!important}
    body.enterprise-ui[data-user-role="veterinarian"] #mainContent.vet-vaccinations-page #vaccineFormPanel{position:static!important;width:100%!important;max-width:720px!important;height:auto!important;min-height:0!important;max-height:none!important;overflow:visible!important}
    body.enterprise-ui[data-user-role="veterinarian"] #mainContent.vet-vaccinations-page .vet-vaccine-list-card{width:100%!important;height:auto!important;min-height:0!important;max-height:none!important}
    </style>
    <?php if($m=flash('success')):?><div class="alert alert-success"><?=e($m)?></div><?php endif;?>
    <?php if($vaccineError): ?><div class="alert alert-danger" role="alert"><?=e($vaccineError)?></div><?php endif; ?>
    <section class="metric-grid compact-metrics">
        <?php foreach([
            ['syringe','Vaccine records','total_vaccines','All vaccination entries.'],
            ['paw','Monitored pets','pets_vaccinated','Pets with vaccination history.'],
            ['clock','Due soon','due_soon','Upcoming follow-ups in 60 days.'],
            ['alert','Overdue','overdue','Vaccinations needing follow-up.']
        ] as [$icon,$label,$key,$description]):?>
        <article class="metric-card"><span class="metric-icon"><?=ui_icon($icon)?></span><div><small><?=$label?></small><strong><?=intval($vaccineSummary[$key]??0)?></strong><p><?=$description?></p></div></article>
        <?php endforeach;?>
    </section>
        <div class="soft-card vet-form-card vet-entry-card" id="vaccineFormPanel" hidden><div class="vet-form-title"><span class="pet-icon"><?=ui_icon('plus')?></span><div><h3>Add Vaccine</h3></div></div><form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="save_vaccine"><label class="form-label fw-bold mb-1">Pet</label><select class="form-select" name="pet_id"><?php $pets=$conn->query("SELECT id,name FROM pets WHERE verification_status='approved'"); while($p=$pets->fetch_assoc()): ?><option value="<?=$p['id']?>"><?=e($p['name'])?></option><?php endwhile;?></select><label class="form-label fw-bold mb-1">Vaccine Name</label><input class="form-control" name="vaccine_name" list="vaccineNameSuggestions" placeholder="Vaccine" required><label class="form-label fw-bold mb-1">Date Given</label><input class="form-control" type="date" name="date_given"><div class="field-help">Use the actual administration date.</div><label class="form-label fw-bold mb-1">Next Due Date</label><input class="form-control" type="date" name="next_due_date"><div class="field-help">Use the next booster or follow-up date.</div><label class="form-label fw-bold mb-1">Administered By</label><input class="form-control" value="<?=e($vetName)?>" readonly><small class="field-help">Current logged-in veterinarian</small><label class="form-label fw-bold mb-1">Remarks</label><input class="form-control" name="remarks" list="vaccineRemarksSuggestions" placeholder="Remarks"><datalist id="vaccineNameSuggestions"><option value="Rabies Vaccine"><option value="5-in-1 Vaccine (DHPPi)"><option value="6-in-1 Vaccine"><option value="8-in-1 Vaccine"><option value="Kennel Cough Vaccine"><option value="FVRCP Vaccine"><option value="FeLV Vaccine"><?php $suggest=$conn->query("SELECT DISTINCT vaccine_name value FROM vaccinations WHERE TRIM(vaccine_name)<>'' ORDER BY id DESC LIMIT 40");while($x=$suggest->fetch_assoc()):?><option value="<?=e($x['value'])?>"><?php endwhile;?></datalist><datalist id="vaccineRemarksSuggestions"><?php $suggest=$conn->query("SELECT DISTINCT remarks value FROM vaccinations WHERE TRIM(COALESCE(remarks,''))<>'' ORDER BY id DESC LIMIT 40");while($x=$suggest->fetch_assoc()):?><option value="<?=e($x['value'])?>"><?php endwhile;?></datalist><button class="btn btn-primary w-100 mt-2">Save</button><button class="button-secondary mt-2" type="button" id="vaccineFormClose">Close form</button></form></div>

            <nav class="surface-card" aria-label="Vaccination lists" style="display:flex;gap:12px;flex-wrap:wrap;padding:16px;margin-bottom:16px">
<a class="<?=$vaccinationView==='upcoming'?'button-primary':'button-secondary'?>" href="?view=upcoming" <?=$vaccinationView==='upcoming'?'aria-current="page"':''?>>Upcoming doses</a>
<a class="<?=$vaccinationView==='history'?'button-primary':'button-secondary'?>" href="?view=history" <?=$vaccinationView==='history'?'aria-current="page"':''?>>Vaccination history</a>
</nav>
<form class="surface-card admin-record-finder" method="GET"><input type="hidden" name="view" value="<?=e($vaccinationView)?>"><div class="admin-record-finder-heading"><div><span class="eyebrow">Record search</span><h2>Browse vaccination records</h2></div><label class="entries-select">Show<select name="per_page" onchange="this.form.submit()"><?=render_per_page_options($perPage,[6,12,18,24,"full"])?></select></label></div><div class="admin-record-search"><input class="form-control" type="search" name="q" value="<?=e($vaccine_search)?>" placeholder="Search pet, vaccine, administered by" aria-label="Search vaccinations">
<select class="form-select" name="filter" aria-label="Vaccination status" <?=$vaccinationView==='history'?'hidden disabled':''?> onchange="this.form.submit()"><?php foreach(['all'=>'All','due_soon'=>'Due soon','overdue'=>'Overdue','scheduled'=>'Scheduled'] as $key=>$label):?><option value="<?=$key?>" <?=$vaccine_filter===$key?'selected':''?>><?=e($label)?> (<?=intval($filterCounts[$key]??0)?>)</option><?php endforeach;?></select>
<select class="form-select" name="pet_id" aria-label="Filter by pet"><option value="0">All approved pets</option><?php $petOptions=$conn->query("SELECT id,name FROM pets WHERE verification_status='approved' ORDER BY name");while($po=$petOptions->fetch_assoc()):?><option value="<?=$po['id']?>" <?=$pet_filter===(int)$po['id']?'selected':''?>><?=e($po['name'])?></option><?php endwhile;?></select>
<select class="form-select" name="sort" aria-label="Sort vaccinations"><?php foreach(['default'=>'Default order','az'=>'Vaccine name A-Z','za'=>'Vaccine name Z-A'] as $key=>$label):?><option value="<?=$key?>" <?=$vaccine_sort===$key?'selected':''?>><?=$label?></option><?php endforeach;?></select><button class="button-primary" type="submit">Search</button><a class="button-secondary" href="?view=<?=e($vaccinationView)?>">Clear</a></div></form>
<?php $rows=$conn->query("SELECT v.*,p.name pet_name,p.owner_id,p.species,p.breed,p.pet_photo,u.full_name owner_name,u.phone,rr.last_sent FROM vaccinations v JOIN pets p ON v.pet_id=p.id LEFT JOIN users u ON u.id=p.owner_id LEFT JOIN (SELECT entity_id,MAX(created_at) last_sent FROM audit_logs WHERE entity_type='vaccination' AND action IN ('Sent vaccination reminder','Sent vaccination follow-up notification') GROUP BY entity_id) rr ON rr.entity_id=v.id $vaccine_where ORDER BY $vaccineOrder LIMIT $perPage OFFSET $offset"); ?>
<?php include '../includes/vaccination_list.php'; ?>
<script>
(()=>{
    const toggle=document.getElementById('vaccineFormToggle');
    const panel=document.getElementById('vaccineFormPanel');
    const draft=<?=json_encode($vaccineDraft,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;
    for(const [name,value] of Object.entries(draft)) {
        const field=panel.querySelector(`[name="${name}"]`);
        if(field)field.value=value;
    }
    const setExpanded=expanded=>{
        panel.hidden=!expanded;
        toggle.setAttribute('aria-expanded',String(expanded));
        document.getElementById('vaccineFormChevron').textContent=expanded?'\u25b4':'\u25be';
    };
    toggle.addEventListener('click',()=>setExpanded(panel.hidden));
    if(Object.keys(draft).length)setExpanded(true);
    document.getElementById('vaccineFormClose').addEventListener('click',()=>{setExpanded(false);toggle.focus();});
})();
</script>
</main></div><?php include "../includes/footer.php"; ?>
