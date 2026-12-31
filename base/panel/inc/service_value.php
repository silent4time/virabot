<?php
function vb_service_value(array $row): string
{
    $raw = trim((string)($row['value'] ?? ''));
    $data = json_decode($raw, true);
    if (is_string($data)) {
        $raw = $data;
        $data = json_decode($raw, true);
    }
    $unit = static function ($value, string $suffix): string {
        if (!is_numeric($value) || (float)$value < 0) return '';
        if ((float)$value === 0.0) return $suffix === 'روز' ? 'زمان نامحدود' : 'حجم نامحدود';
        return rtrim(rtrim(number_format((float)$value, 3, '.', ','), '0'), '.') . ' ' . $suffix;
    };
    if (!is_array($data)) {
        if (is_numeric($raw)) {
            if (($row['type']??'') === 'extra_time_user') return $unit($raw,'روز');
            if (($row['type']??'') === 'extra_user') return $unit($raw,'گیگابایت');
        }
        return $raw==='' || in_array($raw[0], ['{','['],true) ? '—' : mb_substr($raw,0,80);
    }
    if (isset($data['old_panel'],$data['new_panel']) && is_scalar($data['old_panel']) && is_scalar($data['new_panel'])) {
        return 'از '.$data['old_panel'].' به '.$data['new_panel'];
    }
    $volume=$data['volumebuy']??$data['volume_value']??$data['Volume_constraint']??null;
    $days=$data['Service_time']??$data['day']??null;
    $parts=array_filter([$unit($volume,'گیگابایت'),$unit($days,'روز')]);
    return $parts ? implode(' · ',$parts) : '—';
}
