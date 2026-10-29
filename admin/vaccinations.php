<?php
require_once "../config/database.php";
require_once "../includes/functions.php";
require_role('admin');
require_once __DIR__.'/../includes/vaccination_save.php';
ensure_vaccination_completion_schema($conn);
ensure_review_workflow_schema($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_fail();
    $vaccinationId=(int)($_POST['vaccination_id']??0);
    $stmt=$conn->prepare("SELECT v.*,p.name pet_name,p.owner_id,u.full_name owner_name FROM vaccinations v JOIN pets p ON v.pet_id=p.id JOIN users u ON p.owner_id=u.id WHERE v.id=? LIMIT 1");
    $stmt->bind_param('i',$vaccinationId);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();
    if(!$row){
        flash('error','Vaccination record not found.');
    } elseif ($row['completed_by_record_id']) {
        flash('error','This follow-up is already completed.');
    } elseif (!$row['next_due_date']) {
        flash('error','This vaccination has no follow-up date.');
    } else {
        $limit=$conn->prepare("SELECT COUNT(*) c,MAX(created_at) last_sent FROM audit_logs WHERE entity_type='vaccination' AND entity_id=? AND action IN ('Sent vaccination reminder','Sent vaccination follow-up notification') AND created_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)");
        $limit->bind_param('i',$vaccinationId);$limit->execute();$recent=$limit->get_result()->fetch_assoc();
        if((int)$recent['c']>=1){
            flash('error','Reminder limit reached for this vaccination. Only one reminder may be sent within 24 hours.');
        } else {
            $due=$row['next_due_date']?date('M d, Y',strtotime($row['next_due_date'])):'the scheduled due date';
            $notificationId=notify_user($conn,(int)$row['owner_id'],'Vaccination reminder',$row['pet_name'].' has a vaccination due on '.$due.'.','vaccine',null);
            if (!$notificationId) {
                flash('error','The reminder could not be created.');
                redirect_to('admin/vaccinations.php');
            }
            log_action($conn,'Sent vaccination reminder','vaccination',$vaccinationId,'Reminder sent for '.$row['pet_name'].' to client account #'.(int)$row['owner_id'].'.');
            flash('success','Vaccination reminder sent and recorded.');
        }
    }
    redirect_to('admin/vaccinations.php');
}

$statusFilter=$_GET['status']??'all';if(!in_array($statusFilter,['all','overdue','due_soon','scheduled','unscheduled'],true))$statusFilter='all';
$q=trim($_GET['q']??'');
$speciesOptions=$conn->query("SELECT DISTINCT species FROM pets WHERE species IS NOT NULL AND TRIM(species)<>'' ORDER BY species")->fetch_all(MYSQLI_ASSOC);
$vetOptions=$conn->query("SELECT id,full_name FROM users WHERE role='veterinarian' AND status='active' AND deleted_at IS NULL ORDER BY full_name")->fetch_all(MYSQLI_ASSOC);
$speciesFilter=trim($_GET['species']??'all');
$validSpecies=array_map(fn($row)=>$row['species'],$speciesOptions);if($speciesFilter!=='all'&&!in_array($speciesFilter,$validSpecies,true))$speciesFilter='all';
$vetFilter=(int)($_GET['vet']??0);if($vetFilter&&!in_array($vetFilter,array_map(fn($row)=>(int)$row['id'],$vetOptions),true))$vetFilter=0;
$vaccinationView=($_GET['view']??(isset($_GET['vaccination_id'])?'history':'upcoming'))==='history'?'history':'upcoming';
$conditions=[];
if($vaccinationView==='upcoming')$conditions[]="v.completed_by_record_id IS NULL AND v.next_due_date IS NOT NULL";
if($vaccinationView==='history')$statusFilter='all';
$selectedVaccination = filter_var($_GET['vaccination_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
if ($selectedVaccination > 0) $conditions[]='v.id='.$selectedVaccination;
if($statusFilter==='overdue')$conditions[]="v.completed_by_record_id IS NULL AND v.next_due_date<CURDATE()";
elseif($statusFilter==='due_soon')$conditions[]="v.completed_by_record_id IS NULL AND v.next_due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 60 DAY)";
elseif($statusFilter==='scheduled')$conditions[]="v.completed_by_record_id IS NULL AND v.next_due_date>DATE_ADD(CURDATE(),INTERVAL 60 DAY)";
elseif($statusFilter==='unscheduled')$conditions[]="v.completed_by_record_id IS NULL AND v.next_due_date IS NULL";
if($speciesFilter!=='all')$conditions[]="p.species='".$conn->real_escape_string($speciesFilter)."'";
if($vetFilter)$conditions[]='v.administered_by_id='.$vetFilter;
if($q!==''){$safe=$conn->real_escape_string($q);$conditions[]="(p.name LIKE '%$safe%' OR p.species LIKE '%$safe%' OR u.full_name LIKE '%$safe%' OR u.phone LIKE '%$safe%' OR v.vaccine_name LIKE '%$safe%' OR v.administered_by LIKE '%$safe%')";}
$where=$conditions?'WHERE '.implode(' AND ',$conditions):'';
$totalVaccines=(int)$conn->query("SELECT COUNT(*) c FROM vaccinations")->fetch_assoc()['c'];
$monitoredPets=(int)$conn->query("SELECT COUNT(DISTINCT pet_id) c FROM vaccinations")->fetch_assoc()['c'];
$dueSoon=(int)$conn->query("SELECT COUNT(*) c FROM vaccinations WHERE completed_by_record_id IS NULL AND next_due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 60 DAY)")->fetch_assoc()['c'];
$overdue=(int)$conn->query("SELECT COUNT(*) c FROM vaccinations WHERE completed_by_record_id IS NULL AND next_due_date<CURDATE()")->fetch_assoc()['c'];
$scheduled=(int)$conn->query("SELECT COUNT(*) c FROM vaccinations WHERE completed_by_record_id IS NULL AND next_due_date>DATE_ADD(CURDATE(),INTERVAL 60 DAY)")->fetch_assoc()['c'];
$unscheduled=(int)$conn->query("SELECT COUNT(*) c FROM vaccinations WHERE completed_by_record_id IS NULL AND next_due_date IS NULL")->fetch_assoc()['c'];
$summaryRecords=$conn->query("SELECT v.id,v.vaccine_name,v.next_due_date,p.name pet_name,p.species,u.full_name owner_name FROM vaccinations v JOIN pets p ON v.pet_id=p.id JOIN users u ON p.owner_id=u.id ORDER BY v.created_at DESC,v.id DESC LIMIT 12")->fetch_all(MYSQLI_ASSOC);
$summaryPets=$conn->query("SELECT p.id,p.name,p.species,u.full_name owner_name,COUNT(v.id) vaccine_count,MAX(v.next_due_date) latest_due FROM vaccinations v JOIN pets p ON v.pet_id=p.id JOIN users u ON p.owner_id=u.id GROUP BY p.id ORDER BY p.name LIMIT 12")->fetch_all(MYSQLI_ASSOC);
$summaryDue=$conn->query("SELECT v.id,v.vaccine_name,v.next_due_date,p.name pet_name,u.full_name owner_name FROM vaccinations v JOIN pets p ON v.pet_id=p.id JOIN users u ON p.owner_id=u.id WHERE v.completed_by_record_id IS NULL AND v.next_due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 60 DAY) ORDER BY v.next_due_date LIMIT 20")->fetch_all(MYSQLI_ASSOC);
$summaryOverdue=$conn->query("SELECT v.id,v.vaccine_name,v.next_due_date,p.name pet_name,u.full_name owner_name FROM vaccinations v JOIN pets p ON v.pet_id=p.id JOIN users u ON p.owner_id=u.id WHERE v.completed_by_record_id IS NULL AND v.next_due_date<CURDATE() ORDER BY v.next_due_date LIMIT 20")->fetch_all(MYSQLI_ASSOC);
function vaccination_popup_html(array $rows,string $mode='record'):string{
    if(!$rows)return '<div class="empty-state compact"><p>No matching vaccination records.</p></div>';
    $html='<div class="dashboard-detail-list">';
    foreach($rows as $row){
        if($mode==='pet'){
            $html.='<a class="dashboard-detail-entry" href="'.e(app_url('admin/pets.php?pet_id='.(int)$row['id'].'&return_to=admin/vaccinations.php')).'"><span><b>'.e($row['name']).' · '.e($row['species']).'</b><small>'.e($row['owner_name']).'</small><em>'.intval($row['vaccine_count']).' vaccination record'.((int)$row['vaccine_count']===1?'':'s').'</em></span><strong>View</strong></a>';
        } else {
            $due=!empty($row['next_due_date'])?date('M d, Y',strtotime($row['next_due_date'])):'No next dose scheduled';
            $html.='<a class="dashboard-detail-entry" href="'.e(app_url('admin/vaccinations.php?vaccination_id='.$row['id'])).'"><span><b>'.e($row['pet_name']).' · '.e($row['vaccine_name']).'</b><small>'.e($row['owner_name']).'</small><em>Next due: '.e($due).'</em></span><strong>Open</strong></a>';
        }
    }
    return $html.'</div>';
}
[$page,$perPage,$offset]=pagination_values(5,20);
$totalFiltered=(int)$conn->query("SELECT COUNT(*) c FROM vaccinations v JOIN pets p ON v.pet_id=p.id JOIN users u ON p.owner_id=u.id $where")->fetch_assoc()['c'];
$vaccinationOrder=$vaccinationView==='history'?'v.date_given DESC,v.id DESC':'v.next_due_date ASC,v.id ASC';
$rows=$conn->query("SELECT v.*,p.name pet_name,p.species,p.breed,p.pet_photo,u.full_name owner_name,u.phone,u.email,rr.last_sent,rr.sent_24h FROM vaccinations v JOIN pets p ON v.pet_id=p.id JOIN users u ON p.owner_id=u.id LEFT JOIN (SELECT entity_id vaccination_id,MAX(created_at) last_sent,SUM(created_at>=DATE_SUB(NOW(),INTERVAL 24 HOUR)) sent_24h FROM audit_logs WHERE entity_type='vaccination' AND action IN ('Sent vaccination reminder','Sent vaccination follow-up notification') GROUP BY entity_id) rr ON rr.vaccination_id=v.id $where ORDER BY $vaccinationOrder LIMIT $perPage OFFSET $offset");
$title='Vaccination Monitoring';include "../includes/header.php";include "../includes/navbar.php";
?>
<div class="layout"><?php include "../includes/admin_sidebar.php";?><main class="content admin-vaccinations-page" id="mainContent">
<header class="page-heading"><div><span class="eyebrow">Preventive care</span><h1>Vaccination Monitoring</h1></div><a class="button-primary" href="record_vaccination.php">Record dose given</a><a class="button-secondary" href="<?=app_url('admin/reports.php')?>"><?=ui_icon('chart')?>Open reports</a></header>
<?php if($m=flash('success')):?><div class="alert alert-success" role="status"><?=e($m)?></div><?php endif;?><?php if($m=flash('error')):?><div class="alert alert-danger" role="alert"><?=e($m)?></div><?php endif;?>
<section class="metric-grid compact-metrics"><button type="button" class="metric-card" data-record-detail='<?=e(json_encode(['title'=>'Vaccine records','eyebrow'=>'Recent vaccination entries','html'=>vaccination_popup_html($summaryRecords)]))?>'><span class="metric-icon"><?=ui_icon('syringe')?></span><div><small>Vaccine records</small><strong><?=$totalVaccines?></strong><p>Open recent vaccination entries.</p></div></button><button type="button" class="metric-card" data-record-detail='<?=e(json_encode(['title'=>'Monitored pets','eyebrow'=>'Pets with vaccination history','html'=>vaccination_popup_html($summaryPets,'pet')]))?>'><span class="metric-icon info"><?=ui_icon('paw')?></span><div><small>Monitored pets</small><strong><?=$monitoredPets?></strong><p>Review pets with vaccination history.</p></div></button><button type="button" class="metric-card" data-record-detail='<?=e(json_encode(['title'=>'Vaccinations due soon','eyebrow'=>'Next 60 days','html'=>vaccination_popup_html($summaryDue)]))?>'><span class="metric-icon warning"><?=ui_icon('clock')?></span><div><small>Due soon</small><strong><?=$dueSoon?></strong><p>Open upcoming follow-ups.</p></div></button><button type="button" class="metric-card" data-record-detail='<?=e(json_encode(['title'=>'Overdue vaccinations','eyebrow'=>'Immediate follow-up','html'=>vaccination_popup_html($summaryOverdue)]))?>'><span class="metric-icon danger"><?=ui_icon('alert')?></span><div><small>Overdue</small><strong><?=$overdue?></strong><p>Open overdue vaccination records.</p></div></button></section>
<nav class="surface-card" aria-label="Vaccination lists" style="display:flex;gap:12px;flex-wrap:wrap;padding:16px;margin-bottom:16px">
<a class="<?=$vaccinationView==='upcoming'?'button-primary':'button-secondary'?>" href="?view=upcoming" <?=$vaccinationView==='upcoming'?'aria-current="page"':''?>>Upcoming doses</a>
<a class="<?=$vaccinationView==='history'?'button-primary':'button-secondary'?>" href="?view=history" <?=$vaccinationView==='history'?'aria-current="page"':''?>>Vaccination history</a>
</nav>
<section class="surface-card admin-record-finder"><div class="admin-record-finder-heading"><div><span class="eyebrow">Record search</span><h2>Browse vaccination records</h2></div><form class="vaccination-show-controls" method="GET"><input type="hidden" name="view" value="<?=e($vaccinationView)?>"><input type="hidden" name="status" value="<?=e($statusFilter)?>"><input type="hidden" name="q" value="<?=e($q)?>"><input type="hidden" name="species" value="<?=e($speciesFilter)?>"><input type="hidden" name="vet" value="<?=$vetFilter?>"><label class="entries-select">Show<select class="unified-show-select" name="per_page" onchange="this.form.submit()"><?=render_per_page_options($perPage)?></select></label></form></div><form class="admin-record-search" method="GET"><input type="hidden" name="view" value="<?=e($vaccinationView)?>"><select class="form-select" name="status" aria-label="Vaccination status" <?=$vaccinationView==='history'?'hidden disabled':''?>><?php $tabs=['all'=>['All upcoming',$dueSoon+$overdue+$scheduled],'overdue'=>['Overdue',$overdue],'due_soon'=>['Due soon',$dueSoon],'scheduled'=>['Scheduled',$scheduled]];foreach($tabs as $key=>$tab):?><option value="<?=e($key)?>" <?=$statusFilter===$key?'selected':''?>><?=e($tab[0])?> (<?=intval($tab[1])?>)</option><?php endforeach;?></select><input type="hidden" name="per_page" value="<?=e(per_page_value($perPage))?>"><input class="form-control" type="search" name="q" value="<?=e($q)?>" placeholder="Search pet, owner, phone, vaccine, or veterinarian" aria-label="Search vaccinations"><select class="form-select" name="species" aria-label="Animal type"><option value="all">All animal types</option><?php foreach($speciesOptions as $option):?><option value="<?=e($option['species'])?>" <?=$speciesFilter===$option['species']?'selected':''?>><?=e($option['species'])?></option><?php endforeach;?></select><select class="form-select" name="vet" aria-label="Veterinarian"><option value="0">All veterinarians</option><?php foreach($vetOptions as $vet):?><option value="<?=$vet['id']?>" <?=$vetFilter===(int)$vet['id']?'selected':''?>><?=e($vet['full_name'])?></option><?php endforeach;?></select><button class="button-primary" type="submit">Search</button><a class="button-secondary" href="?<?=e(http_build_query(['view'=>$vaccinationView,'per_page'=>per_page_value($perPage)]))?>">Clear</a></form>
</section><?php include '../includes/vaccination_list.php'; ?>
<script>(()=>{const id=new URL(location.href).searchParams.get('vaccination_id');if(!id)return;const row=document.querySelector(`[data-vaccination-id="${CSS.escape(id)}"]`);if(row)setTimeout(()=>row.click(),100);})();</script>
</main></div><?php include "../includes/footer.php";?>
