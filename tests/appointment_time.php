<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/../includes/appointment_time.php';
$now=new DateTimeImmutable('2026-10-21 20:21:30',new DateTimeZone('Asia/Shanghai'));
foreach(['2026-10-20T23:59','2026-10-21T20:20','2026-10-21T20:21','2026-10-21T20:21:30','2026-02-30T21:00','tomorrow','2026-10-21T25:00','2026-10-21T12:20:00Z'] as $value) {
 if(future_appointment_time($value,$now)!==null)throw new RuntimeException('Invalid or past time accepted: '.$value);
}
foreach(['2026-10-21T20:22','2026-10-21T12:22:00Z','2026-10-21T20:22:00+08:00'] as $value) {
 if(future_appointment_time($value,$now)!=='2026-10-21 20:22:00')throw new RuntimeException('Future time incorrectly converted');
}
if(future_appointment_time('2026-10-22T00:00',$now)!=='2026-10-22 00:00:00')throw new RuntimeException('Next day rejected');
date_default_timezone_set('America/New_York');
if(future_appointment_time('2026-10-21T20:22',$now)!=='2026-10-21 20:22:00')throw new RuntimeException('Host timezone affected clinic time');
echo "PASS past dates, past times today, exact-now, future times, invalid dates, UTC offsets and host timezone independence.\n";
