<?php
function vb_bulk_products(PDO $pdo,array $input): int {
    $ids=$input['ids']??[];
    $op=$input['operation']??'';
    $columns=['renew'=>'renew_price','price_pct'=>'price_product','renew_pct'=>'renew_price','inherit'=>'renew_price','price'=>'price_product','volume'=>'Volume_constraint','days'=>'Service_time','category'=>'category','panel'=>'Location','enabled'=>'vb_enabled'];
    if(!is_array($ids)||!$ids||count($ids)>500||!is_string($op)||($op!=='delete'&&!isset($columns[$op])))
        throw new InvalidArgumentException('بین ۱ تا ۵۰۰ محصول و یک عملیات را انتخاب کنید.');
    foreach($ids as $id){
        if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,9}$/D',$id))throw new InvalidArgumentException('شناسهٔ نامعتبر.');
    }
    $ids=array_unique($ids);
    if(($input['confirmed']??'')!==(string)count($ids))throw new InvalidArgumentException('تعداد انتخاب‌ها را بررسی کنید.');
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    $pdo->beginTransaction();
    try{
        $args=[];
        $sql='DELETE FROM product';
        if($op!=='delete'){
            $value=$op==='inherit'?'':($input[$op]??null);
            if(!is_string($value))throw new InvalidArgumentException('مقدار را وارد کنید.');
            if($op==='inherit'){
                $value=null;
            }elseif(str_ends_with($op,'_pct')){
                $value=strtr(trim($value),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789')));
                if(!preg_match('/^[+-]?\d{1,4}$/D',$value)||(int)$value< -100||(int)$value>1000)
                    throw new InvalidArgumentException('درصد باید عدد صحیح بین منفی ۱۰۰ و ۱۰۰۰ باشد.');
            }elseif($op==='enabled'){
                if(!in_array($value,['0','1'],true))throw new InvalidArgumentException('وضعیت نامعتبر است.');
            }elseif($op==='category'){
                if($value==='none')$value='';
                else{
                    $row=db_fetch($pdo,'SELECT remark FROM category WHERE id=?'.$lock,[$value]);
                    if(!$row||!ctype_digit($value))throw new InvalidArgumentException('دسته پیدا نشد.');
                    $value=$row['remark'];
                }
            }elseif($op==='panel'){
                $row=db_fetch($pdo,'SELECT name_panel FROM marzban_panel WHERE id=?'.$lock,[$value]);
                if(!$row||!ctype_digit($value))throw new InvalidArgumentException('پنل پیدا نشد.');
                $value=$row['name_panel'];
            }else{
                $value=strtr(trim($value),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789')));
                if(!preg_match('/^\d{1,12}$/D',$value)||(!in_array($op,['price','renew'],true)&&(int)$value>999999))
                    throw new InvalidArgumentException('یک عدد صحیح غیرمنفی در بازهٔ مجاز وارد کنید.');
                $value=(string)(int)$value;
            }
            $sql='UPDATE product SET '.$columns[$op].'=?';
            $args[]=$value;
        }
        $where=" WHERE id IN ($marks)";
        if(count(db_fetchAll($pdo,'SELECT id FROM product'.$where.$lock,array_values($ids)))!==count($ids))
            throw new InvalidArgumentException('فهرست محصولات تغییر کرده است. دوباره انتخاب کنید.');
        if(in_array($op,['panel','enabled','price'],true)){
            $guard=['panel'=>'1=1','enabled'=>'price_product+0<=0','price'=>'vb_enabled=1'][$op];
            if(($op==='panel'||($op==='enabled'&&$value==='1')||($op==='price'&&$value==='0')) &&
                db_count($pdo,'SELECT COUNT(*) FROM product'.$where.' AND nv_imported=1 AND '.$guard,array_values($ids)))
                throw new InvalidArgumentException('پنل محصول ویرانت ثابت است و قیمت فروش آن هنگام فعال‌سازی باید مثبت باشد.');
        }
        if(str_ends_with($op,'_pct')){
            $rows=db_fetchAll($pdo,'SELECT id,price_product,renew_price,nv_imported,vb_enabled FROM product'.$where,array_values($ids));
            foreach($rows as $row){
                $base=$op==='renew_pct'?($row['renew_price']??$row['price_product']):$row['price_product'];
                if(!is_numeric($base)||$base<0||$base>999999999999)throw new InvalidArgumentException('قیمت پایه معتبر نیست.');
                $next=(int)round($base*(100+(int)$value)/100);
                if($next>999999999999 || ($op==='price_pct' && $next===0 && $row['nv_imported'] && $row['vb_enabled']))
                    throw new InvalidArgumentException('قیمت حاصل مجاز نیست. هیچ محصولی تغییر نکرد.');
                db_query($pdo,$sql.' WHERE id=?',[$next,$row['id']]);
            }
        }else db_query($pdo,$sql.$where,array_merge($args,array_values($ids)));
        $pdo->commit();
        return count($ids);
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $e;
    }
}
