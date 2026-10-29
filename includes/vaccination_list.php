<?php
$history=$vaccinationView==='history';
$area=($_SESSION['role']??'')==='admin'?'admin':'vet';
$today=$conn->query('SELECT CURDATE() d')->fetch_assoc()['d'];
$soon=(new DateTimeImmutable($today))->modify('+60 days')->format('Y-m-d');
$pageParams=$area==='admin'?['status'=>$statusFilter,'q'=>$q,'species'=>$speciesFilter,'vet'=>$vetFilter]:['filter'=>$vaccine_filter,'q'=>$vaccine_search,'pet_id'=>$pet_filter,'sort'=>$vaccine_sort];
$pageParams['view']=$vaccinationView;
$pageParams['per_page']=per_page_value($perPage);
$pageParams['_anchor']='vaccinationFollowups';
?>
<section class="surface-card management-table-card" id="vaccinationFollowups">
<div class="section-heading"><div><h2><?=$history?'Vaccination history':'Upcoming doses'?></h2><p class="field-help"><?=$history?'Saved vaccination records. Older records with a missing date are clearly marked.':'Doses still waiting to be given, including overdue doses. Due soon means within 60 days.'?></p></div></div>
<div class="table-scroll-only"><table class="data-table vaccination-table"><thead><tr><th>Pet</th><th>Owner</th><th>Vaccine</th><?php if($history): ?><th>Date given</th><th>Administered by</th><th>Client confirmation</th><?php else: ?><th>Due date</th><th>Status</th><th>Last reminder</th><?php endif; ?><th>Action</th></tr></thead><tbody>
<?php if(!$rows->num_rows): ?><tr><td colspan="7"><?=$history?'No vaccination records match these filters.':'No upcoming doses match these filters.'?></td></tr><?php endif; ?>
<?php while($r=$rows->fetch_assoc()):
    $status=$r['next_due_date']<$today?'Overdue':($r['next_due_date']<=$soon?'Due soon':'Scheduled');
    $tone=$status==='Overdue'?'danger':($status==='Due soon'?'warning':'success');
    $confirmation=$r['confirmation_notification_id']?'Added to client inbox':'No confirmation recorded';
    $next=$r['completed_by_record_id']?'The next dose was already recorded.':($r['next_due_date']?:'No next dose scheduled');
    $detail=['title'=>$r['pet_name'].' — '.$r['vaccine_name'],'eyebrow'=>'Vaccination record','fields'=>['Owner'=>$r['owner_name']?:'Not recorded','Date given'=>$r['date_given']?:'Date not recorded','Administered by'=>$r['administered_by']?:'Not recorded','Next dose'=>$next,'Client confirmation'=>$confirmation,'Remarks'=>$r['remarks']?:'No remarks']];
    if($r['completed_by_record_id']) {$detail['action_url']=app_url($area.'/vaccinations.php?view=history&vaccination_id='.(int)$r['completed_by_record_id']);$detail['action_label']='View newer vaccination';}
?>
<tr data-vaccination-id="<?=(int)$r['id']?>" data-record-detail='<?=e(json_encode($detail))?>'>
<td><div class="table-identity"><?=pet_avatar_markup($r,'small')?><div><b><?=e($r['pet_name'])?></b><small><?=e($r['species'])?></small></div></div></td>
<td><?=e($r['owner_name']?:'Not recorded')?></td><td><?=e($r['vaccine_name'])?></td>
<?php if($history): ?>
<td><?=$r['date_given']?e(date('M d, Y',strtotime($r['date_given']))):'Date not recorded'?></td><td><?=e($r['administered_by']?:'Not recorded')?></td><td><?=e($confirmation)?></td>
<td><button type="button" class="button-secondary" data-record-detail='<?=e(json_encode($detail))?>'>View record</button></td>
<?php else: ?>
<td><?=e(date('M d, Y',strtotime($r['next_due_date'])))?></td><td><span class="badge text-bg-<?=$tone?>"><?=$status?></span></td><td><?=$r['last_sent']?e(date('M d, Y h:i A',strtotime($r['last_sent']))):'No reminder sent'?></td>
<td><a class="button-primary" href="record_vaccination.php?vaccination_id=<?=(int)$r['id']?>">Record dose given</a>
<form method="POST" data-confirm-message="Send a vaccination reminder to the owner?"><?=csrf_field()?><?php if($area==='vet'): ?><input type="hidden" name="action" value="send_owner_notification"><?php endif; ?><input type="hidden" name="vaccination_id" value="<?=(int)$r['id']?>"><button class="button-secondary" type="submit">Send reminder</button></form></td>
<?php endif; ?></tr><?php endwhile; ?></tbody></table></div>
<?=render_pagination($page,$perPage,$totalFiltered,$pageParams)?>
</section>
