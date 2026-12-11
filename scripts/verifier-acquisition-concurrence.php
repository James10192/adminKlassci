<?php
// Standalone integration check, only on isolated CI MySQL/MariaDB.
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\User;
use App\Models\AcquisitionDemoSlot;
use App\Services\Saas\DemoScheduling;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
if(!app()->environment('testing')||DB::connection()->getDriverName()!=='mysql'||DB::connection()->getDatabaseName()!=='acquisition_test'){
    fwrite(STDERR,"Refusing to run outside isolated acquisition_test CI database.\n");exit(2);
}
if(($argv[1]??'')==='worker'){
    [$ignored,$mode,$owner,$lead,$slot,$barrier]=$argv;
    // Announce readiness after boot, then synchronize the start of both calls.
    file_put_contents($barrier.'.'.$lead,'ready');
    $deadline=microtime(true)+15;
    while(!is_file($barrier)){clearstatcache();if(microtime(true)>$deadline)exit(3);usleep(10000);}
    try{app(DemoScheduling::class)->book(User::findOrFail((int)$owner),$lead,0,$slot);echo "booked\n";exit(0);}
    catch(ValidationException $e){echo "conflict\n";exit(0);}
}
$operator=fn($role)=>User::create(['name'=>'CI concurrency fixture','email'=>Str::uuid().'@example.invalid','password'=>Str::random(32),'role'=>$role,'is_active'=>true]);
$admin=$operator('super_admin');$sales=$operator('sales');
$leads=[];for($i=0;$i<2;$i++){
    $id=(string)Str::uuid();
    DB::table('acquisition_leads')->insert(['id'=>$id,'request_key'=>(string)Str::uuid(),'payload_digest'=>str_repeat('a',64),'product'=>'college','status'=>'contacted','assigned_to'=>$sales->id,'contact_payload'=>Crypt::encryptString('{}'),'created_at'=>now(),'updated_at'=>now()]);
    $leads[]=$id;
}
$start=now('Africa/Abidjan')->addDay()->setTime(9,0)->format('Y-m-d H:i');
$slot=app(DemoScheduling::class)->publish($admin,$sales->id,$start);
$barrier=sys_get_temp_dir().'/klassci-acquisition-'.Str::uuid();
$processes=[];
try{
    foreach($leads as $id){
        $p=new Process([PHP_BINARY,__FILE__,'worker',(string)$sales->id,$id,$slot,$barrier],base_path());
        $p->setTimeout(30);$p->start();$processes[]=$p;
    }
    $deadline=microtime(true)+15;
    while(!is_file($barrier.'.'.$leads[0])||!is_file($barrier.'.'.$leads[1])){clearstatcache();if(microtime(true)>$deadline)throw new RuntimeException('Workers did not reach barrier.');usleep(10000);}
    touch($barrier);
    $out=[];foreach($processes as $p){$p->wait();if(!$p->isSuccessful())throw new RuntimeException($p->getErrorOutput().$p->getOutput());$out[]=trim($p->getOutput());}
    sort($out);
    if($out!==['booked','conflict'])throw new RuntimeException('Unexpected outcomes: '.json_encode($out));
    $booked=AcquisitionDemoSlot::findOrFail($slot);
    if($booked->state!=='booked'||!in_array($booked->lead_id,$leads,true)||DB::table('acquisition_demo_events')->where('slot_id',$slot)->where('action','booked')->count()!==1)throw new RuntimeException('Inconsistent reservation.');
    echo "PASS two independent workers, one booking, one conflict; ".DB::selectOne('select version() as version')->version.PHP_EOL;
}finally{
    foreach($processes as $p)if($p->isRunning())$p->stop();
    foreach($leads as $id)@unlink($barrier.'.'.$id);
    @unlink($barrier);
}
