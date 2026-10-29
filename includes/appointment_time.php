<?php
// Appointment wall times are stored in the clinic's UTC+8 timezone.
function future_appointment_time(string $value, ?DateTimeImmutable $now=null): ?string {
    $value=trim($value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})?$/D',$value)) return null;
    $zone=new DateTimeZone('Asia/Shanghai');
    try {
        $date=new DateTimeImmutable($value,$zone);
        $errors=DateTimeImmutable::getLastErrors();
        if ($errors && ($errors['warning_count'] || $errors['error_count'])) return null;
        $date=$date->setTimezone($zone);
        // Storage has second precision; compare the time that will actually be saved.
        $stored=$date->format('Y-m-d H:i:s');
        if (new DateTimeImmutable($stored,$zone) <= ($now??new DateTimeImmutable('now',$zone))) return null;
        return $stored;
    } catch (Throwable $error) { return null; }
}
