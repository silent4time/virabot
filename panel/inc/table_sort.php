<?php
// Only fixed SQL expressions from the calling page can reach ORDER BY.
function vb_table_order(array $columns,string $default,string $key): string {
    $index=filter_var($_GET['sort']??null,FILTER_VALIDATE_INT);
    if($index===false || !isset($columns[$index]))return $default;
    $direction=($_GET['dir']??'')==='desc'?' DESC':' ASC';
    return $columns[$index].$direction.', '.$key.$direction;
}
function vb_sort_suffix(): string {
    return '&sort='.(int)($_GET['sort']??-1).'&dir='.(($_GET['dir']??'')==='desc'?'desc':'asc');
}
