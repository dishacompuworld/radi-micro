<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\ServerStats;
use App\Http\Controllers\NewMicrotikController;
use App\Http\Controllers\PPPoEUserController;
use App\Http\Controllers\FetchapiController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\FetchSNMP;
use App\Http\Controllers\WaController;
use App\Http\Controllers\Auth\PermissionController;
use App\Http\Controllers\Auth\RoleController;
use App\Http\Controllers\Auth\UserController;
use App\Http\Controllers\LogController;
use App\Http\Controllers\OltLogController;
use App\Http\Controllers\HuaweiOltLogController;
use App\Http\Controllers\AlertMessageController;
use App\Http\Controllers\HuwaieSnmpController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\PrtgApiController;
use App\Http\Controllers\SendMail;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\NotificationController;


Route::get('/', function () {
    return view('auth.login');
});

// Route::get('/dashboard', function () {
//     return view('dashboard');
// })->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {


    Route::get('dashboard',[DashboardController::class,'index'])->name('dashboard');
    Route::get('dashboard/subscriber-chart', [DashboardController::class, 'getSubscriberChartDataAjax'])->name('dashboard.subscriber.chart');

    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('notifications/summary', [NotificationController::class, 'summary'])->name('notifications.summary');
    Route::get('notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');
    Route::delete('notifications/delete-all', [NotificationController::class, 'deleteAll'])->name('notifications.delete-all');

    
    Route::get('',[DashboardController::class,'Index']);

    // Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/logout', [ProfileController::class, 'logout'])->name('logout');

    // Route::resource('users', UserController::class);

    Route::resource('users',UserController::class);

    // Route::get('profile',[UserController::class,'profile'])->name('profile');
    Route::get('profileedit',[UserController::class,'edit'])->name('profile.edit');
    Route::post('profile/{user}',[UserController::class,'updateProfile'])->name('profile.update');
    Route::put('profile/update-password/{user}',[UserController::class,'updatePassword'])->name('update-password');


    Route::resource('server', ServerController::class);

    Route::resource('permissions',PermissionController::class)->only(['index','store','update','destroy']);
    Route::resource('roles',RoleController::class);

    Route::get('stats', [ServerStats::class, 'index'])->name('stats.index');
    Route::get('stats/{id}', [ServerController::class, 'show'])->name('stats.show');

    Route::get('system-health', [NewMicrotikController::class, 'getSystemHealth'])->name('microtik.system.health');
    Route::get('ip-neighbors', [NewMicrotikController::class, 'getIpNeighbors'])->name('microtik.ip.neighbors');
    Route::get('shedule', [NewMicrotikController::class, 'shedule'])->name('shedule.show');
    Route::get('scripts', [NewMicrotikController::class, 'readScripts'])->name('microtik.scripts');
    Route::get('showservices', [NewMicrotikController::class, 'showServices'])->name('show.services');
    Route::get('logs', [NewMicrotikController::class, 'viewLogs'])->name('microtik.logs');
    Route::get('log', [NewMicrotikController::class, 'viewLog'])->name('microtik.log');
    Route::get('log/udp', [NewMicrotikController::class, 'fetchUdpLogs'])->name('microtik.log.udp');
    Route::get('microtik-logs/status', [NewMicrotikController::class, 'udpStatus'])->name('microtik.logs.status');
    Route::get('microtik-logs/recent', [NewMicrotikController::class, 'udpRecent'])->name('microtik.logs.recent');
    Route::post('microtik-logs/start', [NewMicrotikController::class, 'udpStart'])->name('microtik.logs.start');
    Route::post('microtik-logs/stop', [NewMicrotikController::class, 'udpStop'])->name('microtik.logs.stop');
    Route::post('microtik-logs/delete', [NewMicrotikController::class, 'udpDeleteLogs'])->name('microtik.logs.delete');
    Route::post('log/login', [NewMicrotikController::class, 'microtikLogin'])->name('microtik.log.login');
    Route::post('log/logout', [NewMicrotikController::class, 'microtikLogout'])->name('microtik.log.logout');
    Route::get('log/stream', [NewMicrotikController::class, 'streamLog'])->name('microtik.log.stream');
    Route::get('systemhistory', [NewMicrotikController::class, 'getSystemHistory'])->name('system.history');
    Route::get('viewCommand', [NewMicrotikController::class, 'viewCommand'])->name('view.command');
    Route::get('traffic-chart/{serverId}/{username}', [NewMicrotikController::class, 'showTrafficChart'])->name('traffic.chart');
    Route::get('ppp-traffic', [NewMicrotikController::class, 'getPppTraffic'])->name('microtik.ppp.traffic');
    Route::get('live-traffic-data', [NewMicrotikController::class, 'getRealTimeTraffic'])->name('microtik.live.traffic.data');
    Route::get('live-traffic-stream', [NewMicrotikController::class, 'streamTraffic'])->name('microtik.live.traffic.stream');
    Route::get('showservices', [NewMicrotikController::class, 'showServices'])->name('show.services');
    Route::post('pptp/update', [NewMicrotikController::class, 'updatePptp'])->name('pptp.update');
    Route::post('l2tp/update', [NewMicrotikController::class, 'updateL2tp'])->name('l2tp.update');
    Route::post('telnet/update', [NewMicrotikController::class, 'updateTelnet'])->name('telnet.update');
    Route::post('wwwssl/update', [NewMicrotikController::class, 'updateWwwssl'])->name('wwwssl.update');
    Route::post('www/update', [NewMicrotikController::class, 'updateWww'])->name('www.update');
    Route::post('ssh/update', [NewMicrotikController::class, 'updateSsh'])->name('ssh.update');
    Route::post('winbox/update', [NewMicrotikController::class, 'updateWinbox'])->name('winbox.update');
    Route::get('servicestatus', [NewMicrotikController::class, 'showServiceStatus'])->name('service.status');
    Route::get('systemhistory', [NewMicrotikController::class, 'getSystemHistory'])->name('system.history');
    Route::get('viewCommand', [NewMicrotikController::class, 'viewCommand'])->name('view.command');
    Route::post('runCommand', [NewMicrotikController::class, 'runCommand'])->name('run.command');
    Route::get('liveservertraffic', [NewMicrotikController::class, 'liveservertraffic'])->name('live.server.traffic');

    Route::get('locationdetails',[FetchapiController::class, 'locationdetails'])->name('locationdetails.show');
    Route::get('showsubscriber',[FetchapiController::class, 'subscriberDetails'])->name('subscriber.show');
    Route::get('subscribermicrotik',[FetchapiController::class, 'subscriberDtlFromMicrotik'])->name('subscriber.microtik');
    Route::get('testapi', [FetchapiController::class, 'testapi'])->name('testapi.show');
    Route::get('accessrequest', [FetchapiController::class, 'accessrequest'])->name('show.accesslogs');
    Route::get('adminaccessrequest', [FetchapiController::class, 'adminaccesslog'])->name('admin.accesslogs');
    Route::get('subscriberaccessrequest', [FetchapiController::class, 'subscriberaccessrequest'])->name('subscriber.accessrequest');
    Route::get('subscriberaccessrequestdelete', [FetchapiController::class, 'subscriberaccessrequestdelete'])->name('subscriber.accessrequest.delete');
    Route::get('onlineusers', [FetchapiController::class, 'onlineradius'])->name('show.onlineusers');
    Route::get('resetmac', [FetchapiController::class, 'resetmac'])->name('reset.mac');
    Route::get('macreset', [FetchapiController::class, 'macreset'])->name('mac.reset');
    Route::get('enablesubscriber', [FetchapiController::class, 'enablesubscriber'])->name('enable.subscriber');
    Route::get('disablesubscriber', [FetchapiController::class, 'disablesubscriber'])->name('disable.subscriber');
    Route::get('speedchange', [FetchapiController::class, 'overrightspeed'])->name('speed.change');
    Route::get('searchsubscriber', [FetchapiController::class, 'searchsubscriber'])->name('search.subscriber');
    Route::get('searchsubscriberall', [FetchapiController::class, 'searchsubscriberall'])->name('search.subscriberall');
    Route::get('disabledsubscribers', [FetchapiController::class, 'getdisablesubscribers'])->name('get.disabledsubscribers');
    // Route::get('allactiveusersservice', [FetchapiController::class, 'allactiveusersservice'])->name('get.activeusers.service');

    // Route::get('allsubcount', [FetchapiController::class, 'allactiveusers'])->name('all.activeuser');
    
    //findmacvendor
    Route::get('findmacvendor', [FetchapiController::class, 'findmacvendor'])->name('find.mac.vendor');
    Route::get('findmac', [FetchapiController::class, 'findmac'])->name('find.mac');


    Route::get('location',[LocationController::class, 'show'])->name('location.show');
    Route::get('insertlocation/{name}/{url}',[LocationController::class, 'insert'])->name('location.insert');
    Route::get('deletelocation/{name}',[LocationController::class, 'deleted'])->name('location.delete');


    Route::get('packages', [PackageController::class, 'show'])->name('packages.show');
    Route::post('insertdeletepackage',[PackageController::class, 'insertdelete'])->name('package.insertdelete');

    
    Route::get('fetchontnames', [FetchSNMP::class, 'getontnames'])->name('get.ont.names');
    Route::get('fetchontpowers', [FetchSNMP::class, 'getontpowers'])->name('get.ont.powers');
    Route::get('insertopintodb', [FetchSNMP::class, 'insertintodb'])->name('insertop.into.db');
    Route::get('showopticalpowers', [FetchSNMP::class, 'showop'])->name('show.opticalpowers');
    Route::get('assignont', [FetchSNMP::class, 'assignpower'])->name('assign.ont');
    Route::get('getontpower', [FetchSNMP::class, 'getontpower'])->name('refresh.ont.power');
    Route::get('updateop', [FetchSNMP::class, 'updateop'])->name('update.ont.power');
    Route::get('deleteont', [FetchSNMP::class, 'deleteont'])->name('delete.ont');
    Route::get('editont', [FetchSNMP::class, 'renameont'])->name('edit.ont');
    Route::get('olt-logs', [OltLogController::class, 'index'])->name('olt.logs');
    Route::post('olt-logs/start', [OltLogController::class, 'start'])->name('olt.logs.start');
    Route::post('olt-logs/stop', [OltLogController::class, 'stop'])->name('olt.logs.stop');
    Route::post('olt-logs/delete', [OltLogController::class, 'deleteLogs'])->name('olt.logs.delete');
    Route::get('olt-logs/status', [OltLogController::class, 'status'])->name('olt.logs.status');
    Route::get('olt-logs/recent', [OltLogController::class, 'recent'])->name('olt.logs.recent');
    Route::get('addont', [FetchSNMP::class, 'addont'])->name('add.ont');
    Route::get('deregister', [FetchSNMP::class, 'deregistont'])->name('de.register');
    Route::get('registeront', [FetchSNMP::class, 'registont'])->name('ont.register');
    Route::get('rebootont', [FetchSNMP::class, 'rebootont'])->name('reboot.ont');

    Route::get('huwaiedashboard', [HuwaieSnmpController::class, 'index'])->name('huwaie.dashboard');
    Route::get('huwaiedashboard/logs', [HuaweiOltLogController::class, 'index'])
        ->name('huwaie.logs');
    Route::get('huwaiedashboard/logs/recent', [HuaweiOltLogController::class, 'recent'])
        ->name('huwaie.logs.recent');
    Route::post('huwaiedashboard/logs/clear', [HuaweiOltLogController::class, 'clearLogs'])
        ->name('huwaie.logs.clear');
    Route::get('huwaiedashboard/logs/traps/status', [HuaweiOltLogController::class, 'trapStatus'])
        ->name('huwaie.logs.traps.status');
    Route::post('huwaiedashboard/logs/traps/start', [HuaweiOltLogController::class, 'startTrapListener'])
        ->name('huwaie.logs.traps.start');
    Route::post('huwaiedashboard/logs/traps/stop', [HuaweiOltLogController::class, 'stopTrapListener'])
        ->name('huwaie.logs.traps.stop');
    Route::get('huwaiedashboard/kpis', [HuwaieSnmpController::class, 'refreshDashboardKpis'])
        ->name('huwaie.dashboard.kpis');
    Route::get('huwaiedashboard/discovered-onts', [HuwaieSnmpController::class, 'refreshDashboardDiscovery'])
        ->name('huwaie.dashboard.discovery');
    Route::get('huwaiedashboard/service-port-kpis', [HuwaieSnmpController::class, 'refreshDashboardServicePortKpis'])
        ->name('huwaie.dashboard.service-port-kpis');
    Route::get('huwaiedashboard/add-ont', [HuwaieSnmpController::class, 'addOnt'])->name('huwaie.onts.create');
    Route::get('huwaiedashboard/add-ont/pon/{ponIndex}', [HuwaieSnmpController::class, 'fetchOntsForPon'])
        ->name('huwaie.onts.by-pon');
    Route::get('huwaiedashboard/add-ont/discover', [HuwaieSnmpController::class, 'fetchDiscoveredOnts'])
        ->middleware('permission:huwaie-discover-ont')
        ->name('huwaie.onts.discover');
    Route::post('huwaiedashboard/configuration/save', [HuwaieSnmpController::class, 'saveOltConfiguration'])
        ->middleware('role:admin|super-admin')
        ->name('huwaie.configuration.save');
    Route::post('huwaiedashboard/onts/refresh', [HuwaieSnmpController::class, 'refreshOnts'])
        ->middleware('role:admin|super-admin')
        ->name('huwaie.onts.refresh');
    Route::post('huwaiedashboard/onts/rx-power', [HuwaieSnmpController::class, 'refreshOntRxPower'])
        ->middleware('role:admin|super-admin')
        ->name('huwaie.onts.refresh-rx-power');
    Route::post('huwaiedashboard/onts/reboot', [HuwaieSnmpController::class, 'rebootOnt'])
        ->middleware('role:admin|super-admin')
        ->name('huwaie.onts.reboot');
    Route::get('huwaiedashboard/service-ports/list', [HuwaieSnmpController::class, 'servicePorts'])
        ->name('huwaie.service-ports.list');
    Route::get('huwaiedashboard/service-ports/pon/{ponIndex}', [HuwaieSnmpController::class, 'servicePortsForPon'])
        ->name('huwaie.service-ports.by-pon');
    Route::post('huwaiedashboard/service-ports/refresh', [HuwaieSnmpController::class, 'refreshServicePorts'])
        ->middleware('role:admin|super-admin')
        ->name('huwaie.service-ports.refresh');
    Route::post('huwaiedashboard/service-ports/status', [HuwaieSnmpController::class, 'updateServicePortStatus'])
        ->middleware('role:admin|super-admin')
        ->name('huwaie.service-ports.status');
    Route::get('huwaiedashboard/service-ports', [HuwaieSnmpController::class, 'editService'])->name('huwaie.service-ports.index');
    Route::post('huwaiedashboard/onts', [HuwaieSnmpController::class, 'storeOnt'])
        ->middleware('role:admin|super-admin')
        ->name('huwaie.onts.store');
    Route::put('huwaiedashboard/onts', [HuwaieSnmpController::class, 'updateOnt'])
        ->middleware(['role:admin|super-admin', 'permission:edit-huwaie-description'])
        ->name('huwaie.onts.update');
    Route::delete('huwaiedashboard/onts', [HuwaieSnmpController::class, 'destroyOnt'])
        ->middleware('role:admin|super-admin')
        ->name('huwaie.onts.destroy');
    Route::post('huwaiedashboard/service-ports', [HuwaieSnmpController::class, 'storeServicePort'])
        ->middleware('role:admin|super-admin')
        ->name('huwaie.service-ports.store');
    Route::put('huwaiedashboard/service-ports', [HuwaieSnmpController::class, 'updateServicePort'])
        ->middleware('role:admin|super-admin')
        ->name('huwaie.service-ports.update');
    Route::delete('huwaiedashboard/service-ports', [HuwaieSnmpController::class, 'destroyServicePort'])
        ->middleware('role:admin|super-admin')
        ->name('huwaie.service-ports.destroy');

    Route::get('whatsappmsg', [WaController::class, 'sendtext'])->name('whatsapp.msg');
    Route::post('send-image', [WaController::class, 'sendImage'])->name('send.image');

    Route::get('alllogs', [LogController::class, 'show'])->name('show.alllogs');
    Route::get('delete', [LogController::class, 'delete'])->name('delete.log');
    Route::get('showlogs', [LogController::class, 'showlogs'])->name('show.log');

    Route::post('alert-messages', [AlertMessageController::class, 'store'])->name('alert.store');
    Route::get('alert-messages', [AlertMessageController::class, 'index'])->name('alert.index');
    Route::get('alert-messages/create', [AlertMessageController::class, 'create'])->name('alert.create');
    Route::get('alert-messages/{id}', [AlertMessageController::class, 'show'])->name('alert.show');
    Route::get('alert-messages/{id}/edit', [AlertMessageController::class, 'edit'])->name('alert.edit');
    Route::put('alert-messages/{id}', [AlertMessageController::class, 'update'])->name('alert.update');
    Route::delete('alert-messages/{id}', [AlertMessageController::class, 'destroy'])->name('alert.destroy');

    Route::get('prtgapitest', [PrtgApiController::class, 'getMsebStatusData'])->name('prtg.api');
    Route::get('historygraph', [PrtgApiController::class, 'historygraph'])->name('history.graph');
    Route::get('allsensors', [PrtgApiController::class, 'allsensors'])->name('all.sensors');
    Route::get('/svg1', [PrtgApiController::class, 'generateSVG1']); 
    Route::get('/svg2', [PrtgApiController::class, 'generateSVG2']);
    Route::get('livegraph', [PrtgApiController::class, 'liveGraph'])->name('live.graph');
    Route::get('livegraph/image', [PrtgApiController::class, 'getLiveGraphImage'])->name('live.graph.image');
    Route::get('messsages', [PrtgApiController::class, 'getMessages'])->name('ptrg.messsages');
    Route::get('live-graph', [PrtgApiController::class, 'showLiveGraph'])->name('live.graph.page'); // Renamed for clarity
    Route::get('checkmseb',[PrtgApiController::class, 'getMsebStatusData'])->name('check.mseb');
    Route::get('mseb-info', [PrtgApiController::class, 'getMsebInfoAjax'])->name('admin.dashboard.mseb');
    Route::get('temp-info', [PrtgApiController::class, 'getTempInfoAjax'])->name('admin.dashboard.temp');


    Route::get('pppoe/newactive', [PPPoEUserController::class, 'newactiveserver'])->name('pppoe.newactive');
    // Route::get('pppoe/newactive', [PPPoEUserController::class, 'testactiveserver'])->name('pppoe.newactive');
    
    Route::get('pppoe/allactivenew', [PPPoEUserController::class, 'allactivenew'])->name('pppoe.allactivenew');
    Route::get('pppoe/deleted', [PPPoEUserController::class, 'deleted'])->name('pppoe.deleted');
    Route::get('pppoe/delet', [PPPoEUserController::class, 'delet'])->name('pppoe.delet');
    Route::get('pppoe/ping', [PPPoEUserController::class, 'ping'])->name('pppoe.ping');
    Route::get('pppoe/real-time-ping', [PPPoEUserController::class, 'realTimePing'])->name('pppoe.real-time-ping');

    Route::get('sendmail', [SendMail::class, 'sendop'])->name('send.mail');

    Route::get('sendopmail', [SendMail::class, 'sendop'])->name('send.op.mail');

    Route::get('settings',[SettingController::class,'index'])->name('settings');
    Route::post('settings',[SettingController::class,'update'])->name('settings.update');
    Route::post('settings/snmp-toggle',[SettingController::class,'toggleSnmp'])->name('settings.snmp.toggle');

    //TaskController
    Route::post('/task/enable', [TaskController::class, 'enableTask'])->name('task.enable');
    Route::post('/task/disable', [TaskController::class, 'disableTask'])->name('task.disable');
    Route::get('/task/status', [TaskController::class, 'checkTaskStatus'])->name('task.status');
    Route::post('/task/manage', [TaskController::class, 'manageTask'])->name('task.manage');

});

require __DIR__.'/auth.php';
