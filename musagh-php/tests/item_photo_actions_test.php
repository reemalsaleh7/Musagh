<?php
/* HTTP photo actions and optional real-browser layout checks. Disposable configuration ONLY.
 * MUSAGH_MEMBER3_TESTS=1 MUSAGH_CONFIG_FILE=/tmp/musagh-m3-test.<random>/config.php php <this file>
 * MUSAGH_BROWSER_TESTS=1 additionally runs the installed Chrome, without installing dependencies.
 */
require_once __DIR__ . '/member3_test_guard.php';
require_once __DIR__ . '/../src/employee_common.php';
require_once __DIR__ . '/../src/item_photos.php';
$db = member3_test_database();
date_default_timezone_set('Asia/Bahrain');
function pa_row(PDO $db, string $table, array $values): int { return employee_insert($db, $table, $values); }
function pa_account(PDO $db, int $id): array { $s=$db->prepare('SELECT * FROM accounts WHERE id=:id'); $s->execute(['id'=>$id]); return $s->fetch(); }
function pa_photo(PDO $db, int $id): ?string { $s=$db->prepare('SELECT photo_path FROM items WHERE id=:id'); $s->execute(['id'=>$id]); return $s->fetchColumn() ?: null; }
if (($argv[1] ?? '') === '--worker') {
    $data=json_decode(base64_decode($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $db->exec("SET application_name = '".$data['tag']."'");
    echo "READY\n"; flush();
    try { echo json_encode(['saved'=>set_item_photo(pa_account($db, $data['actor']), ['id'=>$data['item']], $data['path'], $data['version'])]); }
    catch (ItemPhotoChanged $e) { echo json_encode(['error'=>'PHOTO_CHANGED']); }
    exit;
}
$passed=0;
function pa_check(bool $ok, string $label): void { global $passed; if (!$ok) throw new RuntimeException($label); $passed++; echo "PASS $label\n"; }
function pa_http(array &$browser, string $path, $body=null, bool $csrf=true, bool $multipart=false, array $extra=[]): array
{
    $c=curl_init(load_config()['app_url'].$path);
    $headers=array_merge($csrf ? ['X-CSRF-Token: '.($browser['csrf']??'')] : [], $extra);
    curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_COOKIEFILE=>$browser['cookies'],CURLOPT_COOKIEJAR=>$browser['cookies'],CURLOPT_TIMEOUT=>20]);
    if ($body!==null) { curl_setopt($c,CURLOPT_POST,true); if (!$multipart) { $headers[]='Content-Type: application/json'; $body=json_encode($body); } curl_setopt($c,CURLOPT_POSTFIELDS,$body); }
    curl_setopt($c,CURLOPT_HTTPHEADER,$headers); $raw=curl_exec($c);
    if ($raw===false) throw new RuntimeException('HTTP test request failed');
    $status=curl_getinfo($c,CURLINFO_RESPONSE_CODE); $size=curl_getinfo($c,CURLINFO_HEADER_SIZE); curl_close($c);
    if (!str_contains(substr($raw,0,$size),'X-Musagh-Test-Database: '.load_config()['database']['name'])) throw new RuntimeException('Unknown HTTP database target');
    $html=substr($raw,$size); if (preg_match('/name="csrf-token" content="([a-f0-9]+)"/',$html,$m)) $browser['csrf']=$m[1];
    return ['status'=>$status,'body'=>$html,'json'=>json_decode($html,true)];
}
function pa_worker(array $data): array
{
    $data['tag']='pa_'.bin2hex(random_bytes(5));
    $process=proc_open([PHP_BINARY,__FILE__,'--worker',base64_encode(json_encode($data))],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (trim((string)fgets($pipes[1]))!=='READY') throw new RuntimeException('Photo worker startup failed');
    return ['process'=>$process,'pipes'=>$pipes,'tag'=>$data['tag']];
}
function pa_worker_result(array $worker): array
{
    $out=stream_get_contents($worker['pipes'][1]); $err=stream_get_contents($worker['pipes'][2]);
    fclose($worker['pipes'][1]); fclose($worker['pipes'][2]);
    if (proc_close($worker['process'])!==0 || $err!=='') throw new RuntimeException('Photo worker failed');
    return json_decode($out,true,512,JSON_THROW_ON_ERROR);
}
function pa_wait_workers(PDO $db, array $workers): void
{
    $s=$db->prepare("SELECT count(*) FROM pg_stat_activity WHERE application_name IN (?,?) AND wait_event_type='Lock'");
    for ($i=0;$i<150;$i++) { $db->query('SELECT pg_stat_clear_snapshot()'); $s->execute(array_column($workers,'tag')); if ((int)$s->fetchColumn()===2) return; usleep(20000); }
    throw new RuntimeException('Photo contenders did not reach the row lock');
}
$root=dirname(load_config()['member3_test_data_dir']); $shops=[]; $ids=[]; $files=[]; $server=null; $failed=false; $workers=[];
$password=bin2hex(random_bytes(16));
try {
    for ($i=0;$i<2;$i++) {
        $shops[]=pa_row($db,'shops',['name_ar'=>'محل الاختبار','name_en'=>'Photo layout fixture','cr_number'=>'TEST-PHOTO-UI-'.bin2hex(random_bytes(5)),'status'=>'active']);
        $db->prepare('INSERT INTO shop_settings (shop_id) VALUES (:id)')->execute(['id'=>$shops[$i]]);
    }
    $branches=[];
    foreach (['branch'=>0,'other'=>0,'foreign'=>1,'viewer'=>0] as $role=>$owner) {
        $branches[$role]=pa_row($db,'branches',['shop_id'=>$shops[$owner],'name_ar'=>'فرع الاختبار','name_en'=>$role]);
        $ids[$role]=pa_row($db,'accounts',['role'=>'branch','shop_id'=>$shops[$owner],'branch_id'=>$branches[$role],
            'display_name_ar'=>'حساب الاختبار','display_name_en'=>$role,'email'=>$role.'-'.bin2hex(random_bytes(5)).'@photo-test.invalid',
            'status'=>'active','password_hash'=>password_hash($password,PASSWORD_DEFAULT),'can_register_inventory'=>$role==='viewer'?'f':'t',
            'can_sell'=>'t','can_transfer'=>'t','can_use_support'=>'t','can_print_invoices'=>'t']);
    }
    foreach (['manager','admin'] as $role) $ids[$role]=pa_row($db,'accounts',['role'=>$role,'shop_id'=>$role==='manager'?$shops[0]:null,
        'display_name_ar'=>'حساب الاختبار','display_name_en'=>$role,'email'=>$role.'-'.bin2hex(random_bytes(5)).'@photo-test.invalid',
        'status'=>'active','password_hash'=>password_hash($password,PASSWORD_DEFAULT)]);
    $actor=pa_account($db,$ids['branch']);
    $item=pa_row($db,'items',['code'=>'MS-'.random_int(1000000,9999999),'shop_id'=>$shops[0],'branch_id'=>$branches['branch'],
        'item_type'=>'ring','description_ar'=>'خاتم ذهب للاختبار وقياس المسافات بين النصوص والحدود',
        'description_en'=>str_repeat('LongDescription',10),'karat'=>21,'weight_mg'=>1250,'cost_fils'=>40000,
        'supplier'=>str_repeat('Supplier',20),'making_basis'=>'per_item','making_value'=>2000,'fees_fils'=>500,'created_by'=>$ids['branch']]);
    $rate=pa_row($db,'gold_rates',['karat'=>24,'currency'=>'BHD','unit'=>'g','price_per_unit_fils'=>48000,'source'=>'TEST-PHOTO-UI','provider_updated_at'=>date('c')]);
    $ticket=pa_row($db,'support_tickets',['ticket_number'=>'T-'.bin2hex(random_bytes(6)),'shop_id'=>$shops[0],'branch_id'=>$branches['branch'],
        'account_id'=>$ids['branch'],'subject'=>'طلب دعم تجريبي','description'=>'Test conversation for spacing.']);
    $png=$root.'/photo.png'; $files[]=$png;
    $chunk = static fn(string $type, string $bytes): string => pack('N', strlen($bytes)).$type.$bytes.pack('N', crc32($type.$bytes));
    file_put_contents($png, "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0))
        .$chunk('IDAT', gzcompress("\x00\xc0\x90\x30")).$chunk('IEND', ''));
    $probe=@stream_socket_server('tcp://127.0.0.1:55474',$errno,$errstr); if (!$probe) throw new RuntimeException('Test HTTP port occupied'); fclose($probe);
    $server=proc_open([PHP_BINARY,'-S','127.0.0.1:55474','-t',realpath(__DIR__.'/../public'),__DIR__.'/member3_test_router.php'],
        [0=>['file','/dev/null','r'],1=>['file',$root.'/photo-http.log','a'],2=>['file',$root.'/photo-http.log','a']],$unused);
    for ($i=0;$i<100;$i++) { $socket=@fsockopen('127.0.0.1',55474,$errno,$errstr,.05); if ($socket) { fclose($socket); break; } usleep(20000); }
    $browsers=[]; $actors=[];
    foreach ($ids as $role=>$id) {
        $actors[$role]=pa_account($db,$id); $files[]=$cookies=tempnam($root,'cookie-'); $browsers[$role]=['cookies'=>$cookies];
        pa_http($browsers[$role],'/index.php');
        pa_check(pa_http($browsers[$role],'/api/login.php',['email'=>$actors[$role]['email'],'password'=>$password])['status']===200,"$role authenticates against disposable app");
        pa_http($browsers[$role],'/account.php');
    }
    $branch=&$browsers['branch'];
    $upload=['item_id'=>$item,'photo'=>new CURLFile($png,'image/png','photo.png')];
    pa_check(pa_http($branch,'/api/inventory/upload-photo.php',$upload,false,true)['status']===403,'upload enforces CSRF');
    pa_check(pa_http($branch,'/api/inventory/upload-photo.php',$upload,true,true)['status']===200,'actual multipart photo upload succeeds');
    $first=pa_photo($db,$item); $files[]=get_photo_folder().'/'.$first;
    pa_check($first!==null && is_file(get_photo_folder().'/'.$first),'upload persists path and private file');
    $html=pa_http($branch,'/item.php?id='.$item)['body'];
    pa_check(str_contains($html,'id="photo-remove"') && str_contains($html,'class="photo-actions"'),'Remove Photo is rendered in the Change Photo action group');
    pa_check(pa_http($browsers['manager'],'/item.php?id='.$item)['status']===200 && str_contains(pa_http($browsers['manager'],'/item.php?id='.$item)['body'],'id="photo-remove"'),'manager sees same photo actions');
    $remove=['item_id'=>$item,'photo_version'=>hash('sha256',$first)];
    pa_check(pa_http($branch,'/api/inventory/remove-photo.php',$remove,false)['status']===403,'remove enforces CSRF');
    foreach (['other'=>404,'foreign'=>404,'viewer'=>403,'admin'=>403] as $role=>$status) {
        pa_check(pa_http($browsers[$role],'/api/inventory/remove-photo.php',$remove)['status']===$status,"$role cannot remove unauthorized photo");
    }
    pa_check(!str_contains(pa_http($browsers['viewer'],'/item.php?id='.$item)['body'],'id="photo-remove"'),'read-only account has no remove action');
    $db->prepare("UPDATE items SET status='archived' WHERE id=:id")->execute(['id'=>$item]);
    pa_check(pa_http($branch,'/api/inventory/remove-photo.php',$remove)['status']===404 && pa_photo($db,$item)===$first,
        'archived item rejects photo removal without changing path');
    $db->prepare("UPDATE items SET status='available' WHERE id=:id")->execute(['id'=>$item]);
    pa_check(pa_http($branch,'/api/inventory/remove-photo.php',['item_id'=>$item,'photo_version'=>'bad'])['status']===422,'malformed photo version rejected');
    $failed_remove=pa_http($branch,'/api/inventory/remove-photo.php',$remove,true,false,['X-M3-Audit-Failure: 1']);
    pa_check($failed_remove['status']===500 && pa_photo($db,$item)===$first && is_file(get_photo_folder().'/'.$first),'failed removal preserves DB path and stored photo');
    pa_check(pa_http($branch,'/api/inventory/upload-photo.php',$upload,true,true)['status']===200,'actual multipart photo change succeeds');
    $second=pa_photo($db,$item); $files[]=get_photo_folder().'/'.$second;
    pa_check($second!==$first && !is_file(get_photo_folder().'/'.$first) && is_file(get_photo_folder().'/'.$second),'change retires only previous unreferenced photo');
    pa_check(pa_http($branch,'/api/inventory/remove-photo.php',$remove)['status']===409 && pa_photo($db,$item)===$second,'stale remove cannot delete newer replacement');
    $remove['photo_version']=hash('sha256',$second);
    pa_check(pa_http($browsers['manager'],'/api/inventory/remove-photo.php',$remove)['status']===200,'manager may remove using same authorization as change');
    pa_check(pa_photo($db,$item)===null && !is_file(get_photo_folder().'/'.$second),'successful removal clears path and retires file');
    $s=$db->prepare("SELECT count(*) FROM activity_log WHERE record_type='item' AND record_id=:id AND action='item_photo_removed'"); $s->execute(['id'=>(string)$item]); $events=$s->fetchColumn();
    pa_check(pa_http($branch,'/api/inventory/remove-photo.php',$remove)['status']===200,'identical removal retry succeeds');
    $s->execute(['id'=>(string)$item]); pa_check($s->fetchColumn()===$events,'no duplicate removal audit for already absent photo');
    $html=pa_http($branch,'/item.php?id='.$item)['body'];
    pa_check(!str_contains($html,'/photo.php?item=') && str_contains($html,'class="item-thumb"') && !str_contains($html,'id="photo-remove"'),'default placeholder returns and remove button disappears');
    $db->prepare('UPDATE accounts SET can_register_inventory=FALSE WHERE id=:id')->execute(['id'=>$ids['branch']]);
    pa_check(pa_http($branch,'/api/inventory/remove-photo.php',$remove)['status']===403,'live permission revocation blocks removal');
    $db->prepare('UPDATE accounts SET can_register_inventory=TRUE WHERE id=:id')->execute(['id'=>$ids['branch']]);

    // A replacement and a stale removal contend on the same row: the new file must always survive.
    if (!is_dir(get_photo_folder())) mkdir(get_photo_folder(),0700,true);
    $old=$item.'-'.bin2hex(random_bytes(6)).'.png'; $new=$item.'-'.bin2hex(random_bytes(6)).'.png';
    foreach ([$old,$new] as $name) { $files[]=get_photo_folder().'/'.$name; copy($png,end($files)); }
    $db->prepare('UPDATE items SET photo_path=:path WHERE id=:id')->execute(['path'=>$old,'id'=>$item]);
    $db->beginTransaction(); $db->prepare('SELECT id FROM items WHERE id=:id FOR UPDATE')->execute(['id'=>$item]);
    $workers[] = pa_worker(['actor'=>$ids['branch'],'item'=>$item,'path'=>null,'version'=>hash('sha256',$old)]);
    $workers[] = pa_worker(['actor'=>$ids['manager'],'item'=>$item,'path'=>$new,'version'=>null]);
    pa_wait_workers($db,$workers); $db->commit();
    foreach ($workers as $w) pa_worker_result($w); $workers=[];
    pa_check(pa_photo($db,$item)===$new && is_file(get_photo_folder().'/'.$new) && !is_file(get_photo_folder().'/'.$old),'concurrent remove and replacement preserve the new referenced photo');
    pa_http($branch,'/api/inventory/remove-photo.php',['item_id'=>$item,'photo_version'=>hash('sha256',$new)]);

    if (getenv('MUSAGH_BROWSER_TESTS')==='1') {
        $fixture=$root.'/browser-fixtures.json'; $files[]=$fixture;
        $users=[]; foreach (['branch','manager','admin','viewer'] as $role) $users[$role]=['email'=>$actors[$role]['email'],'password'=>$password];
        file_put_contents($fixture,json_encode(['base'=>load_config()['app_url'],'database'=>load_config()['database']['name'],
            'root'=>$root,'users'=>$users,'item'=>$item,'shop'=>$shops[0],'ticket'=>$ticket,'photo'=>$png])); chmod($fixture,0600);
        $browser=proc_open(['node',__DIR__.'/ui_spacing_browser_test.mjs',$fixture],
            [0=>['file','/dev/null','r'],1=>['file',$root.'/browser-result.log','w'],2=>['file',$root.'/browser-result.log','a']],$unused);
        $browser_status=proc_close($browser);
        echo file_get_contents($root.'/browser-result.log');
        pa_check($browser_status===0,'real Chrome photo actions and bilingual responsive page checks');
    }
} catch (Throwable $error) { $failed=true; fwrite(STDERR,'FAIL '.$error->getMessage()."\n"); }
finally {
    if ($db->inTransaction()) $db->rollBack();
    foreach ($workers as $w) { proc_terminate($w['process']); proc_close($w['process']); }
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach ($shops as $shop) {
        $s=$db->prepare('SELECT photo_path FROM items WHERE shop_id=:id AND photo_path IS NOT NULL'); $s->execute(['id'=>$shop]);
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $name) $files[]=get_photo_folder().'/'.basename($name);
        foreach (['support_tickets','activity_log','items','shop_settings'] as $table) $db->prepare("DELETE FROM $table WHERE shop_id=:id")->execute(['id'=>$shop]);
        $db->prepare('DELETE FROM accounts WHERE shop_id=:id')->execute(['id'=>$shop]);
        $db->prepare('DELETE FROM branches WHERE shop_id=:id')->execute(['id'=>$shop]);
        $db->prepare('DELETE FROM shops WHERE id=:id')->execute(['id'=>$shop]);
    }
    if (isset($ids['admin'])) { $db->prepare('DELETE FROM activity_log WHERE account_id=:id')->execute(['id'=>$ids['admin']]); $db->prepare('DELETE FROM accounts WHERE id=:id')->execute(['id'=>$ids['admin']]); }
    if (isset($rate)) $db->prepare('DELETE FROM gold_rates WHERE id=:id')->execute(['id'=>$rate]);
    foreach (array_unique($files) as $file) if (is_file($file)) unlink($file);
    echo "Photo fixtures and temporary server cleaned\n";
}
echo "$passed assertions passed; ".($failed?'FAILED':'OK')."\n";
exit($failed?1:0);
