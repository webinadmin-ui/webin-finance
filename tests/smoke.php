<?php
use App\{Records,Reports,Workbook};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\{Spreadsheet,Writer\Xlsx};
require __DIR__.'/../vendor/autoload.php';
$app=require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.connections.sqlite.database'=>':memory:']);
Illuminate\Support\Facades\Artisan::call('migrate',['--force'=>true]);
$book=new Spreadsheet;
foreach(Records::layouts() as $table=>$layout){
    $s=$book->createSheet()->setTitle($layout['sheet']);
    $s->fromArray($layout['headers'],null,'A'.$layout['row']);
    $sample=match($table){
        'journal'=>['2026-09-01',null,'DP',null,null,'1101 - Kas','4101 - Pendapatan jasa website',100,null],
        'accounts'=>['1101 - Kas','1101','Kas','Kas','D',0,0],
        'orders'=>['A1','C1','example.test','2026-09-01','Google Ads','Baru','Bayar','2026-10-01','Demo',1,100,50,10,'2026-01-31'],
        'ads'=>['2026-09-01',80,0,80],
    };
    $s->fromArray($sample,null,'A'.($layout['row']+1));
    if($table==='journal') $s->fromArray($sample,null,'A'.($layout['row']+2));
}
$file=tempnam(sys_get_temp_dir(),'xlsx');
try{
    (new Xlsx($book))->save($file);
    $reader=new Workbook;
    $reader->import($file); $reader->import($file);
    $reports=new Reports; $finance=$reports->finance('2026-09-01','2026-09-30');
    $metrics=$reports->acquisition('2026-09-01','2026-09-30');
    $checks=[DB::table('journal')->count()===2,DB::table('orders')->value('expires')==='2026-02-28',
        array_sum($finance['income'])==200,$finance['flows']['Belum diklasifikasi']==200,
        $metrics['CAC kelompok chat (Rp)']==80,$metrics['Order baru bayar Google Ads']===0];
    if(in_array(false,$checks,true)) throw new RuntimeException('Reconciliation failed: '.json_encode($checks));
    echo "Workbook and reporting checks passed.\n";
}finally{unlink($file);}

function postEntry(array $fields,string $date,int $amount): void {
    $data=Records::validate('journal',['date'=>$date,'debit'=>'1101','credit'=>'4101','amount'=>$amount]);
    App\JournalEntry::save(Illuminate\Http\Request::create('/records/journal','POST',$fields+['date'=>$date]),$data);
}
function verify($condition,string $name): void {
    if(!$condition) throw new RuntimeException($name);
}
$new=['purpose'=>'new','submission'=>(string)Illuminate\Support\Str::uuid(),'order'=>['customer'=>'C2','domain'=>'demo.test',
    'source'=>'Google Ads','kind'=>'Baru','chat'=>'2026-11-01','package'=>'Web','duration'=>'3','start'=>'2026-11-01','value'=>500]];
postEntry($new,'2026-11-02',100);
postEntry($new,'2026-11-02',100);
$order=DB::table('orders')->where('customer','C2')->first();
verify($order->cash==100 && $order->expires==='2027-02-01','Initial payment and service');
postEntry(['purpose'=>'payment','linked_order'=>$order->order_id,'submission'=>(string)Illuminate\Support\Str::uuid()],'2026-11-04',400);
postEntry(['edit'=>DB::table('journal')->where('submission',$new['submission'])->value('id')],'2026-11-05',50);
$order=DB::table('orders')->where('order_id',$order->order_id)->first();
verify($order->paid==='2026-11-04' && $order->cash==450,'Recalculate edited installment');
$metrics=$reports->acquisition('2026-11-01','2026-11-30');
verify($metrics['Order baru bayar Google Ads']===1 && $metrics['Nilai order bayar (Rp)']==500,'One acquisition per order');
$today=Carbon\CarbonImmutable::parse('2027-01-18');
verify(App\SubscriptionAlerts::counts($today)['soon']===1,'14 days including boundary');
foreach(['2027-01-03','2027-02-03','2027-04-30'] as $i=>$expiry){
    App\SubscriptionAlerts::save('demo.test',$expiry,(int)DB::table('ssl_updates')->where('domain','demo.test')->max('id'));
    verify(App\SubscriptionAlerts::counts($today)['ssl']===($i<2?1:0),'SSL inclusive boundaries and reschedule');
}
$renew=$new;
$renew['purpose']='renew'; $renew['submission']=(string)Illuminate\Support\Str::uuid(); $renew['linked_order']=$order->order_id;
$renew['order']['start']='2027-02-01';
postEntry($renew,'2027-01-18',500);
verify(App\SubscriptionAlerts::counts($today)['soon']===0 && App\SubscriptionAlerts::websites()->where('sites.domain','demo.test')->count()===1,'Renewal retains one SSL site');
echo "Journal, acquisition, subscription and SSL checks passed.\n";
$adToken=(string)Illuminate\Support\Str::uuid();
postEntry(['purpose'=>'ad_paid','submission'=>$adToken],'2026-11-06',80);
postEntry(['edit'=>DB::table('journal')->where('submission',$adToken)->value('id')],'2026-12-01',60);
verify(DB::table('ads')->where('month','2026-11-01')->value('spend')==0 && DB::table('ads')->where('month','2026-12-01')->value('bank')==60,'Move ad spend and cash between months');
postEntry(['purpose'=>'cost','linked_order'=>$order->order_id,'submission'=>(string)Illuminate\Support\Str::uuid()],'2026-11-10',60);
verify(DB::table('orders')->where('order_id',$order->order_id)->value('cost')==60,'Linked order cost');

$sales2026=$reports->monthlySales(2026);
verify($sales2026['months'][8]['revenue']==200 && $sales2026['months'][9]['order_value']==100,'Monthly sales Sep/Oct 2026');
verify($sales2026['months'][10]['revenue']==450 && $sales2026['months'][10]['order_value']==500 && $sales2026['months'][10]['order_count']===1,'Monthly sales Nov 2026');

$other=$new;
$other['submission']=(string)Illuminate\Support\Str::uuid();
$other['order']=['customer'=>'C3','domain'=>'other.test','source'=>'Google Ads','kind'=>'Baru','chat'=>'2026-11-01','package'=>'Web','duration'=>'2','start'=>'2026-11-25','value'=>300];
postEntry($other,'2026-11-25',300);
$c2Second=$new;
$c2Second['submission']=(string)Illuminate\Support\Str::uuid();
$c2Second['order']=['customer'=>'C2','domain'=>'demo2.test','source'=>'Google Ads','kind'=>'Repeat order','chat'=>'2026-11-01','package'=>'Web','duration'=>'2','start'=>'2026-11-25','value'=>200];
postEntry($c2Second,'2026-11-25',200);

$otherId=DB::table('orders')->where('domain','other.test')->value('order_id');
verify(App\SubscriptionAlerts::stop('domain','OTHER.TEST','2026-11-26','Pindah vendor')===1,'Stop by domain');
verify(App\SubscriptionAlerts::current()->where('o.order_id',$otherId)->doesntExist(),'Stopped domain excluded from current');
verify(App\SubscriptionAlerts::stopped()->where('o.order_id',$otherId)->exists(),'Stopped domain present in stopped');
verify(App\SubscriptionAlerts::websites()->where('sites.domain','other.test')->doesntExist(),'Stopped domain excluded from SSL');
verify(App\SubscriptionAlerts::reactivate($otherId)===1,'Reactivate stopped order');
verify(App\SubscriptionAlerts::current()->where('o.order_id',$otherId)->exists(),'Reactivated order back in current');

verify(App\SubscriptionAlerts::stop('customer','C2','2026-11-27','Berhenti semua')===2,'Stop all active subscriptions for customer');
verify(App\SubscriptionAlerts::current()->where('o.customer','C2')->count()===0,'Customer stopped orders excluded from current');
verify(App\SubscriptionAlerts::counts($today)['soon']===1,'Only active C3 soon remains');
verify($reports->monthlySales(2026)['months'][10]['order_value']==1000,'Stopped subscriptions preserve historical sales');

DB::table('orders')->insert(['order_id'=>'ORD-PROSPECT','customer'=>'C4','domain'=>'prospect.test','source'=>'Google Ads',
    'kind'=>'Baru','status'=>'Prospek','chat'=>'2026-11-15','paid'=>null,'value'=>null]);
$dailyNov=$reports->customerDaily('2026-11');
verify(count($dailyNov['days'])===30,'November 2026 has 30 days');
verify($dailyNov['days'][0]['weekday']==='Min','Nov 1 2026 is Sunday');
verify($dailyNov['days'][0]['chat_count']===3 && $dailyNov['days'][0]['chat_new_count']===2,'Nov 1 chat counts');
verify($dailyNov['days'][3]['paid_count']===1 && $dailyNov['days'][3]['paid_value']==500,'Nov 4 paid counts');
verify($dailyNov['days'][14]['chat_count']===1 && $dailyNov['days'][14]['paid_count']===0,'Nov 15 prospect counted in chat only');
verify($dailyNov['days'][24]['paid_count']===2 && $dailyNov['days'][24]['paid_value']==500,'Nov 25 paid counts');
verify($dailyNov['totals']['chat_count']===4 && $dailyNov['totals']['paid_count']===3,'Monthly customer chart totals');
verify(isset($dailyNov['trends']['chat']['direction'],$dailyNov['trends']['paid']['direction']) && $dailyNov['days'][0]['chat_ma7']!==null,'Customer daily trends computed');
$rendered=view('customer-charts',['customerComposition'=>$reports->customerComposition(2026,'chat'),'customerCharts'=>$dailyNov,'customerCumulative'=>$reports->customerCumulative(),'customerPattern'=>$reports->customerWeeklyPattern('all','2026-11')])->render();
verify(str_contains($rendered,'Komposisi tipe pelanggan bulanan') && str_contains($rendered,'plot composition') && str_contains($rendered,'Berdasarkan chat pertama kali') && str_contains($rendered,'Berdasarkan pembayaran pertama kali') && str_contains($rendered,'trend-svg') && str_contains($rendered,'Pola mingguan dalam bulan') && str_contains($rendered,'Grafik pelanggan akumulasi semua bulan'),'Customer charts view renders');
DB::table('orders')->insert(['order_id'=>'ORD-ORG','customer'=>'C-ORG','domain'=>'organik.test','source'=>'Organik',
    'kind'=>'Baru','status'=>'Bayar','chat'=>'2026-10-10','paid'=>'2026-10-12','value'=>250]);
$compChat=$reports->customerComposition(2026,'chat');
verify($compChat['months'][9]['organik']===1 && $compChat['months'][10]['google_ads']===3 && $compChat['months'][10]['repeat_order']===1,'Customer composition chat counts');
$compPaid=$reports->customerComposition(2026,'paid');
verify($compPaid['months'][9]['google_ads']===1 && $compPaid['months'][9]['organik']===1 && $compPaid['months'][10]['google_ads']===2 && $compPaid['months'][10]['repeat_order']===1,'Customer composition paid counts');

DB::table('journal')->insert(['date'=>'2026-11-12','debit'=>'6101','credit'=>'1101','amount'=>120,'purpose'=>'general']);
$pl2026=$reports->monthlyProfitLoss(2026);
verify($pl2026['months'][10]['expense']==-120 && $pl2026['months'][10]['profit']==$pl2026['months'][10]['revenue']-120,'Monthly profit/loss Nov 2026');
$dashHtml=view('dashboard',[
    'from'=>'2026-11-01','to'=>'2026-11-30',
    'alerts'=>App\SubscriptionAlerts::counts($today),
    'acquisition'=>$reports->acquisition('2026-11-01','2026-11-30'),
    'monthlySales'=>$reports->monthlySales(2026),
    'monthlyProfitLoss'=>$pl2026,
]+$reports->finance('2026-11-01','2026-11-30'))->render();
verify(str_contains($dashHtml,'Laba rugi bulanan (2026)') && str_contains($dashHtml,'plot laba-rugi-monthly') && str_contains($dashHtml,'zero-line') && str_contains($dashHtml,'lr-pos') && str_contains($dashHtml,'lr-neg') && str_contains($dashHtml,'Laba bersih'),'Dashboard monthly laba rugi chart renders');
echo "Monthly sales, customer daily charts, composition and laba rugi chart checks passed.\n";

$delPay1=(string)Illuminate\Support\Str::uuid();
$delPay2=(string)Illuminate\Support\Str::uuid();
$delCost=(string)Illuminate\Support\Str::uuid();
$delAd=(string)Illuminate\Support\Str::uuid();
$delOrder=['purpose'=>'new','submission'=>$delPay1,'order'=>['customer'=>'C5','domain'=>'delete.test',
    'source'=>'Google Ads','kind'=>'Baru','chat'=>'2026-12-01','package'=>'Web','duration'=>'3','start'=>'2026-12-01','value'=>500]];
postEntry($delOrder,'2026-12-02',150);
$delOrderId=DB::table('orders')->where('domain','delete.test')->value('order_id');
postEntry(['purpose'=>'payment','linked_order'=>$delOrderId,'submission'=>$delPay2],'2026-12-05',350);
postEntry(['purpose'=>'cost','linked_order'=>$delOrderId,'submission'=>$delCost],'2026-12-06',75);
postEntry(['purpose'=>'ad_paid','submission'=>$delAd],'2026-12-10',40);
$bankBefore=DB::table('ads')->where('month','2026-12-01')->value('bank');
$spendBefore=DB::table('ads')->where('month','2026-12-01')->value('spend');
App\JournalEntry::delete(DB::table('journal')->where('submission',$delPay1)->value('id'));
$afterFirst=DB::table('orders')->where('order_id',$delOrderId)->first();
verify($afterFirst->cash==350 && $afterFirst->paid==='2026-12-05','Delete first payment recalculates cash and paid date');
App\JournalEntry::delete(DB::table('journal')->where('submission',$delPay2)->value('id'));
$afterAllPay=DB::table('orders')->where('order_id',$delOrderId)->first();
verify($afterAllPay->cash==0 && $afterAllPay->paid===null,'Delete last payment clears cash and paid date');
App\JournalEntry::delete(DB::table('journal')->where('submission',$delCost)->value('id'));
verify(DB::table('orders')->where('order_id',$delOrderId)->value('cost')==0,'Delete cost journal entry reverses order cost');
App\JournalEntry::delete(DB::table('journal')->where('submission',$delAd)->value('id'));
verify(DB::table('ads')->where('month','2026-12-01')->value('bank')==$bankBefore-40 && DB::table('ads')->where('month','2026-12-01')->value('spend')==$spendBefore-40,'Delete ad journal entry reverses monthly ads');
echo "Journal delete checks passed.\n";
