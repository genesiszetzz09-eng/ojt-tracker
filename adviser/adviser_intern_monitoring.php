<?php
/* ============================================================
   OJTRACK - ADVISER INTERN MONITORING
   DEPARTMENT-SCOPED LIVE MAP

   FORMAT:
   - Students are displayed as an expandable list.
   - Click a student row to expand/collapse.
   - The existing Leaflet map moves into the selected student.
   - Advisers can view shared student locations and history.
   - Adviser access is restricted to the adviser's department.
============================================================ */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../students/company_catalog.php';
require_once __DIR__ . '/adviser_assignment.php';
date_default_timezone_set('Asia/Manila');

const OJT_START = '08:00:00';
const OJT_END = '17:00:00';
const GEOFENCE_RADIUS_METERS = 50;
const TRACKING_STALE_AFTER_SECONDS = 120;

function jsonOut(bool $success, string $message = '', array $extra = [], int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode(
        array_merge(['success'=>$success,'message'=>$message],$extra),
        JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES
    );
    exit;
}

function isTrueValue($v): bool
{
    if($v===true||$v===1||$v==='1') return true;
    return is_string($v)&&in_array(strtolower(trim($v)),
        ['true','yes','granted','accepted','active'],true);
}

function val($doc,array $fields,$default='')
{
    foreach($fields as $f){
        if(is_array($doc)&&array_key_exists($f,$doc)&&$doc[$f]!==null){
            if(!is_string($doc[$f])||trim($doc[$f])!=='')
                return $doc[$f];
        }
        if(is_object($doc)&&isset($doc->$f)){
            if(!is_string($doc->$f)||trim($doc->$f)!=='')
                return $doc->$f;
        }
    }
    return $default;
}

function oid($v): string
{
    return $v instanceof MongoDB\BSON\ObjectId?(string)$v:(string)$v;
}

function normalizeRequest($v): string
{
    $x=strtolower(trim((string)$v));
    if(in_array($x,['accepted','approved','granted'],true)) return 'Accepted';
    if(in_array($x,['declined','denied','rejected'],true)) return 'Declined';
    if(in_array($x,['requested','pending','request','1','true'],true)) return 'Requested';
    return '';
}

function distanceMeters(float $a,float $b,float $c,float $d): float
{
    $R=6371000;
    $dLat=deg2rad($c-$a);
    $dLng=deg2rad($d-$b);
    $x=sin($dLat/2)**2+
       cos(deg2rad($a))*cos(deg2rad($c))*sin($dLng/2)**2;
    return $R*(2*atan2(sqrt($x),sqrt(max(0,1-$x))));
}

function formatDate($v): string
{
    if(!$v) return 'No update';
    try{
        if($v instanceof MongoDB\BSON\UTCDateTime) $v=$v->toDateTime();
        if($v instanceof DateTimeInterface)
            return $v->setTimezone(new DateTimeZone('Asia/Manila'))->format('M d, Y h:i A');
        $t=strtotime((string)$v);
        return $t!==false?date('M d, Y h:i A',$t):'No update';
    }catch(Throwable $e){
        return 'No update';
    }
}

function timestampEpoch($value): ?int
{
    if ($value instanceof MongoDB\BSON\UTCDateTime) {
        return $value->toDateTime()->getTimestamp();
    }
    if ($value instanceof DateTimeInterface) {
        return $value->getTimestamp();
    }
    if (!is_scalar($value) || trim((string)$value) === '') {
        return null;
    }

    $timestamp = strtotime((string)$value);
    return $timestamp === false ? null : $timestamp;
}

function timestampIso($value): string
{
    $timestamp = timestampEpoch($value);
    return $timestamp === null ? '' : date(DateTimeInterface::ATOM, $timestamp);
}

function inOjtHours(): bool
{
    $now=new DateTime('now',new DateTimeZone('Asia/Manila'));
    $minutes=($now->format('H')*60)+$now->format('i');
    return $minutes>=8*60 && $minutes<17*60;
}

function findStudent($students,array $input)
{
    $or=[];
    foreach(['student_number','student_id','studentId','studentID','id_number','school_id'] as $f){
        $v=trim((string)($input[$f]??''));
        if($v!=='') $or[]=[$f=>$v];
    }

    $mid=trim((string)($input['mongo_id']??''));
    if($mid!==''&&preg_match('/^[a-fA-F0-9]{24}$/',$mid)){
        try{$or[]=['_id'=>new MongoDB\BSON\ObjectId($mid)];}catch(Throwable $e){}
    }

    if(!$or) return null;
    return $students->findOne(['$or'=>$or]);
}

function isSharedWithAdviser($student, string $department): bool
{
    return isTrueValue(val($student,['location_shared_with_adviser'],false))
        && strcasecmp(
            trim((string)val($student,['location_shared_department'],'')),
            $department
        )===0;
}

function findAdviserStudent($students, array $input, string $department)
{
    $student=findStudent($students,$input);
    if(!$student) return null;

    $studentDepartment=trim((string)val($student,['department','dept'],''));
    $status=strtolower(trim((string)val(
        $student,
        ['ojt_status','deployment_status'],
        ''
    )));
    return strcasecmp($studentDepartment,$department)===0
        && isSharedWithAdviser($student,$department)
        && in_array($status,['deployed','ready to ojt','ready','active'],true)
        ?$student
        :null;
}

function findDeployment($deployments,string $sid)
{
    if($sid==='') return null;
    $or=[];
    foreach(['student_number','student_id','studentId','studentID','id_number','school_id','id'] as $f)
        $or[]=[$f=>$sid];
    return $deployments->findOne(['$or'=>$or],['sort'=>['_id'=>-1]]);
}

function companyCoordinatePair($source, bool $allowGenericCoordinates = true): array
{
    if (is_object($source)) {
        $source = json_decode(json_encode($source), true) ?: [];
    }
    if (!is_array($source)) {
        return [null, null];
    }

    $latitudeFields = ['company_latitude', 'companyLatitude', 'company_lat', 'companyLat'];
    $longitudeFields = ['company_longitude', 'companyLongitude', 'company_lng', 'companyLng'];
    if ($allowGenericCoordinates) {
        $latitudeFields = array_merge($latitudeFields, ['latitude', 'lat']);
        $longitudeFields = array_merge($longitudeFields, ['longitude', 'lng', 'lon']);
    }

    $lat = val($source, $latitudeFields, null);
    $lng = val($source, $longitudeFields, null);
    if (is_numeric($lat) && is_numeric($lng)) {
        $lat = (float)$lat;
        $lng = (float)$lng;
        if ($lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180) {
            return [$lat, $lng];
        }
    }

    foreach ([
        'company_location', 'location', 'address', 'coordinates',
        'geo', 'geometry', 'geolocation', 'gps', 'company_gps'
    ] as $nestedField) {
        if (!isset($source[$nestedField])) {
            continue;
        }

        $nested = $source[$nestedField];
        if (is_object($nested)) {
            $nested = json_decode(json_encode($nested), true) ?: [];
        }
        if (is_array($nested)) {
            [$nestedLat, $nestedLng] = companyCoordinatePair($nested, true);
            if ($nestedLat !== null && $nestedLng !== null) {
                return [$nestedLat, $nestedLng];
            }
            if (
                array_key_exists(0, $nested) &&
                array_key_exists(1, $nested) &&
                count($nested) >= 2 &&
                is_numeric($nested[0]) &&
                is_numeric($nested[1])
            ) {
                $geoLng = (float)$nested[0];
                $geoLat = (float)$nested[1];
                if ($geoLat >= -90 && $geoLat <= 90 && $geoLng >= -180 && $geoLng <= 180) {
                    return [$geoLat, $geoLng];
                }
            }
        }
    }

    return [null, null];
}

function companyCoords($companies, string $name, $deployment = null, $student = null): array
{
    if ($name !== '') {
        $escapedName = preg_quote($name, '/');
        $company = $companies->findOne([
            '$or' => [
                ['company_name' => ['$regex' => '^' . $escapedName . '$', '$options' => 'i']],
                ['company' => ['$regex' => '^' . $escapedName . '$', '$options' => 'i']],
                ['name' => ['$regex' => '^' . $escapedName . '$', '$options' => 'i']]
            ]
        ]);

        if ($company) {
            [$lat, $lng] = companyCoordinatePair($company);
            if ($lat !== null && $lng !== null) {
                return [$lat, $lng];
            }
        }
    }

    foreach ([$deployment, $student] as $assignment) {
        [$lat, $lng] = companyCoordinatePair($assignment, false);
        if ($lat !== null && $lng !== null) {
            return [$lat, $lng];
        }
    }

    foreach (getDeploymentCompanyCatalog() as $catalogCompany) {
        if (strcasecmp(trim((string)($catalogCompany['name'] ?? '')), $name) !== 0) {
            continue;
        }

        [$lat, $lng] = companyCoordinatePair($catalogCompany);
        if ($lat !== null && $lng !== null) {
            return [$lat, $lng];
        }
    }

    return [null, null];
}

function companyName($student, $deployment): string
{
    $extract = static function ($value) use (&$extract): string {
        if (is_string($value) || is_numeric($value)) {
            return trim((string)$value);
        }
        if (is_object($value)) {
            $value = json_decode(json_encode($value), true) ?: [];
        }
        if (!is_array($value)) {
            return '';
        }
        foreach ([
            'company_name', 'companyName', 'name', 'title',
            'display_name', 'displayName', 'company',
            'chosen_ojt_company', 'chosenOjtCompany',
            'selected_ojt_company', 'selectedOjtCompany',
            'selected_company', 'selectedCompany',
            'assigned_company', 'assignedCompany'
        ] as $field) {
            if (array_key_exists($field, $value)) {
                $name = $extract($value[$field]);
                if ($name !== '') {
                    return $name;
                }
            }
        }
        return '';
    };

    $fields = [
        'company_name', 'company', 'companyName', 'companyNameSelected',
        'assigned_company', 'assignedCompany', 'deployment_company',
        'deploymentCompany', 'ojt_company', 'ojtCompany',
        'chosen_ojt_company', 'chosenOjtCompany', 'chosen_company',
        'chosenCompany', 'selected_ojt_company', 'selectedOjtCompany',
        'selected_company', 'selectedCompany'
    ];

    foreach ([$deployment, $student] as $source) {
        foreach ($fields as $field) {
            $value = val($source, [$field], null);
            $name = $extract($value);
            if ($name !== '') {
                return $name;
            }
        }
    }

    return '';
}

function getStudentId($s): string
{
    return trim((string)val($s,
        ['student_number','student_id','studentId','studentID','id_number','school_id','id'],''));
}

function getStudentLat($s)
{
    $v=val($s,['current_latitude','currentLat','latitude','lat'],null);
    return is_numeric($v)?(float)$v:null;
}

function getStudentLng($s)
{
    $v=val($s,['current_longitude','currentLng','longitude','lng','lon'],null);
    return is_numeric($v)?(float)$v:null;
}

try{
    $students=getStudentsCollection();
    $deployments=$conn->selectCollection('deployments');
    $companies=$conn->selectCollection('ojt_companies');
    $tracking=$conn->selectCollection('ojt_tracking');
}catch(Throwable $e){
    if(isset($_GET['api']))
        jsonOut(false,'MongoDB error: '.$e->getMessage(),[],500);
    die('MongoDB connection error.');
}

if(
    !isset($_SESSION['adviser'])||
    !isset($_SESSION['department'])||
    trim((string)$_SESSION['department'])===''
){
    if(isset($_GET['api']))
        jsonOut(false,'Unauthorized. Please login again.',[],403);
    header('Location: ../adviserlogin.php');
    exit();
}

$department=trim((string)$_SESSION['department']);
$adviserName=trim((string)$_SESSION['adviser']);

/* ============================================================
   API: LIVE STUDENTS
============================================================ */
if(($_GET['api']??'')==='live'){
    $rows=[];
    $total=0;
    $trackingCount=0;
    $insideCount=0;

    try {
        $assignmentAccount = adviserFindCurrentAssignmentAccount($conn);
        $assignedProgramSections = $assignmentAccount === null
            ? []
            : adviserAssignedProgramSections($assignmentAccount['document']);
    } catch (Throwable $e) {
        error_log('Adviser live tracking assignment lookup failed: ' . $e->getMessage());
        jsonOut(false, 'Unable to verify adviser assignments for live tracking.', [], 500);
    }

    if ($assignedProgramSections === []) {
        jsonOut(true, 'No program or section assignments are configured.', [
            'students' => [],
            'total' => 0,
            'tracking' => 0,
            'inside' => 0,
            'server_time' => date('Y-m-d H:i:s'),
            'geofence_radius' => GEOFENCE_RADIUS_METERS
        ]);
    }

    $cursor=$students->find(
        adviserStudentProgramSectionQuery($assignedProgramSections),
        ['sort'=>['_id'=>-1]]
    );

    foreach($cursor as $s){
        if(
            strcasecmp(
                trim((string)val($s,['department','dept'],'')),
                $department
            )!==0||
            !adviserStudentMatchesProgramSection(
                json_decode(json_encode($s),true)?:[],
                $assignedProgramSections
            )||
            !isSharedWithAdviser($s,$department)
        ) continue;

        $status=strtolower(trim((string)val($s,
            ['ojt_status','deployment_status'],'')));

        if(!in_array($status,
            ['deployed','ready to ojt','ready','active'],true))
            continue;

        $total++;

        $sid=getStudentId($s);
        if($sid==='') continue;

        $deployment=findDeployment($deployments,$sid);
        $company=companyName($s,$deployment);
        [$clat,$clng]=companyCoords($companies,$company,$deployment,$s);
        $companyReviewStatus=strtolower(trim((string)val(
            $deployment,
            ['status','approval_status'],
            val($s,['ojt_approval_status'],'')
        )));
        $companyRejected=in_array($companyReviewStatus,['rejected','disapproved'],true);
        $companyPending=$companyReviewStatus==='pending';

        $lat=getStudentLat($s);
        $lng=getStudentLng($s);

        $active=isTrueValue(val($s,
            ['location_tracking_active','tracking_active'],false));
        $latest=null;

        try{
            $latest=$tracking->findOne([
                '$or'=>[
                    ['student_mongo_id'=>$s['_id']],
                    ['student_id'=>$sid]
                ]
            ],['sort'=>['timestamp'=>-1,'_id'=>-1]]);

            if($latest){
                if(is_numeric($latest['latitude']??null))
                    $lat=(float)$latest['latitude'];
                if(is_numeric($latest['longitude']??null))
                    $lng=(float)$latest['longitude'];
            }
        }catch(Throwable $e){
            error_log('Adviser live tracking location lookup failed: ' . $e->getMessage());
            jsonOut(false,'Unable to load current student locations.',[],500);
        }

        $lastLocationValue = val(
            $latest,
            ['timestamp','last_updated','created_at'],
            val($s,['last_location_update','location_updated_at'],null)
        );
        $lastLocationEpoch = timestampEpoch($lastLocationValue);
        $locationFresh = $lastLocationEpoch !== null &&
            $lastLocationEpoch <= time() + 30 &&
            time() - $lastLocationEpoch <= TRACKING_STALE_AFTER_SECONDS;
        $active = $active && inOjtHours() && $locationFresh;

        $distance=null;
        $inside=null;

        if($lat!==null&&$lng!==null&&$clat!==null&&$clng!==null){
            $distance=distanceMeters($lat,$lng,$clat,$clng);
            $inside=$distance<=GEOFENCE_RADIUS_METERS;
        }

        if($active) $trackingCount++;
        if($inside===true) $insideCount++;

        $first=(string)val($s,
            ['first_name','firstname','firstName'],'');
        $last=(string)val($s,
            ['last_name','lastname','lastName'],'');
        $name=trim($first.' '.$last);

        if($name==='')
            $name=(string)val($s,
                ['full_name','fullname','name'],'Unnamed Student');

        $rows[]=[
            'id'=>oid($s['_id']),
            'mongo_id'=>oid($s['_id']),
            'student_id'=>$sid,
            'studentId'=>(string)val($s,['studentId','studentID'],''),
            'id_number'=>(string)val($s,['id_number'],''),
            'school_id'=>(string)val($s,['school_id'],''),
            'name'=>$name,
            'first_name'=>$first,
            'last_name'=>$last,
            'department'=>(string)val($s,['department','dept'],''),
            'academic_program'=>(string)val($s,
                ['academic_program','program','course'],''),
            'company_name'=>$company,
            'company_rejected'=>$companyRejected,
            'company_pending'=>$companyPending,
            'student_lat'=>$lat,
            'student_lng'=>$lng,
            'company_lat'=>$clat,
            'company_lng'=>$clng,
            'distance_meters'=>$distance,
            'inside'=>$inside,
            'tracking_active'=>$active,
            'location_fresh'=>$locationFresh,
            'location_shared'=>true,
            'last_location_update'=>timestampIso($lastLocationValue),
            'ojt_status'=>(string)val($s,
                ['ojt_status','deployment_status'],''),
            'documents_complete'=>isTrueValue(
                val($s,['documents_complete'],false)
            )
        ];
    }

    jsonOut(true,'',[
        'students'=>$rows,
        'total'=>$total,
        'tracking'=>$trackingCount,
        'inside'=>$insideCount,
        'server_time'=>date('Y-m-d H:i:s'),
        'ojt_hours'=>[
            'start'=>OJT_START,
            'end'=>OJT_END
        ],
        'geofence_radius'=>GEOFENCE_RADIUS_METERS
    ]);
}

/* ============================================================
   API: HISTORY
============================================================ */
if(($_GET['api']??'')==='history'){
    $student=findAdviserStudent($students,$_GET,$department);

    if(!$student)
        jsonOut(false,'Student not found.',[],404);

    $sid=getStudentId($student);
    $records=[];

    $or=[['student_mongo_id'=>$student['_id']]];
    if($sid!=='') $or[]=['student_id'=>$sid];

    $cursor=$tracking->find(
        ['$or'=>$or],
        ['sort'=>['timestamp'=>-1,'_id'=>-1],'limit'=>100]
    );

    foreach($cursor as $r){
        $records[]=[
            'latitude'=>is_numeric($r['latitude']??null)
                ?(float)$r['latitude']:null,
            'longitude'=>is_numeric($r['longitude']??null)
                ?(float)$r['longitude']:null,
            'accuracy'=>is_numeric($r['accuracy']??null)
                ?(float)$r['accuracy']:null,
            'distance_meters'=>is_numeric($r['distance_meters']??null)
                ?(float)$r['distance_meters']:null,
            'inside_company'=>isTrueValue(
                $r['inside_company']??false
            ),
            'timestamp'=>formatDate($r['timestamp']??null)
        ];
    }

    jsonOut(true,'',[
        'student_id'=>$sid,
        'history'=>$records
    ]);
}

/* ============================================================
   PAGE DATA
============================================================ */
$rows=[];
$total=0;
$trackingCount=0;
$insideCount=0;

try{
    $cursor=$students->find([],['sort'=>['_id'=>-1]]);

    foreach($cursor as $s){
        if(
            strcasecmp(
                trim((string)val($s,['department','dept'],'')),
                $department
            )!==0||
            !isSharedWithAdviser($s,$department)
        ) continue;

        $status=strtolower(trim((string)val($s,
            ['ojt_status','deployment_status'],'')));

        if(!in_array($status,
            ['deployed','ready to ojt','ready','active'],true))
            continue;

        $total++;

        $sid=getStudentId($s);
        if($sid==='') continue;

        $deployment=findDeployment($deployments,$sid);
        $company=companyName($s,$deployment);
        [$clat,$clng]=companyCoords($companies,$company,$deployment,$s);

        $lat=getStudentLat($s);
        $lng=getStudentLng($s);

        $active=isTrueValue(
            val($s,['location_tracking_active','tracking_active'],false)
        );

        try{
            $latest=$tracking->findOne([
                '$or'=>[
                    ['student_mongo_id'=>$s['_id']],
                    ['student_id'=>$sid]
                ]
            ],['sort'=>['timestamp'=>-1,'_id'=>-1]]);

            if($latest){
                if(is_numeric($latest['latitude']??null))
                    $lat=(float)$latest['latitude'];

                if(is_numeric($latest['longitude']??null))
                    $lng=(float)$latest['longitude'];
            }
        }catch(Throwable $e){}

        $distance=null;
        $inside=null;

        if($lat!==null&&$lng!==null&&$clat!==null&&$clng!==null){
            $distance=distanceMeters(
                $lat,$lng,$clat,$clng
            );
            $inside=$distance<=GEOFENCE_RADIUS_METERS;
        }

        if($active) $trackingCount++;
        if($inside===true) $insideCount++;

        $first=(string)val($s,
            ['first_name','firstname','firstName'],'');
        $last=(string)val($s,
            ['last_name','lastname','lastName'],'');
        $name=trim($first.' '.$last);

        if($name==='')
            $name=(string)val($s,
                ['full_name','fullname','name'],'Unnamed Student');

        $rows[]=[
            'id'=>oid($s['_id']),
            'mongo_id'=>oid($s['_id']),
            'student_id'=>$sid,
            'studentId'=>(string)val($s,
                ['studentId','studentID'],''),
            'id_number'=>(string)val($s,
                ['id_number'],''),
            'school_id'=>(string)val($s,
                ['school_id'],''),
            'name'=>$name,
            'first_name'=>$first,
            'last_name'=>$last,
            'department'=>(string)val($s,
                ['department','dept'],''),
            'academic_program'=>(string)val($s,
                ['academic_program','program','course'],''),
            'company_name'=>$company,
            'student_lat'=>$lat,
            'student_lng'=>$lng,
            'company_lat'=>$clat,
            'company_lng'=>$clng,
            'distance_meters'=>$distance,
            'inside'=>$inside,
            'tracking_active'=>$active,
            'location_shared'=>true,
            'last_location_update'=>formatDate(
                val($s,['last_location_update'],null)
            ),
            'ojt_status'=>(string)val($s,
                ['ojt_status','deployment_status'],''),
            'documents_complete'=>isTrueValue(
                val($s,['documents_complete'],false)
            )
        ];
    }
}catch(Throwable $e){
    error_log('OJTRACK monitoring load: '.$e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>OJTRACK | Intern Monitoring</title>

<link rel="stylesheet"
href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<link rel="stylesheet"
href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">

<style>
*{
    margin:0;
    padding:0;
    box-sizing:border-box;
    font-family:Inter,system-ui,-apple-system,"Segoe UI",Roboto,Arial
}

body{
    background:#eef2f7;
    min-height:100vh;
    color:#0f172a
}

.sidebar{
    width:260px;
    height:100vh;
    background:linear-gradient(180deg,#145214,#1f7a1f);
    position:fixed;
    left:0;
    top:0;
    color:#fff;
    padding:20px;
    overflow:auto;
    box-shadow:5px 0 20px #0002;
    z-index:20
}

.sidebar h2{
    text-align:center;
    margin-bottom:24px;
    font-size:20px;
    letter-spacing:1px
}

.sidebar a{
    display:flex;
    align-items:center;
    gap:12px;
    color:#fff;
    text-decoration:none;
    padding:12px 14px;
    margin-bottom:10px;
    border-radius:10px;
    font-weight:700;
    font-size:15px;
    transition:.25s
}

.sidebar a:hover,
.sidebar a.active{
    background:#90ee9020;
    transform:translateX(6px);
    border-left:3px solid #d9fdd9
}

.department-buttons{
    display:flex;
    flex-direction:row;
    align-items:center;
    min-width:0;
    gap:7px;
    overflow-x:auto;
    padding:3px 2px 7px;
    scrollbar-width:thin;
    scrollbar-color:#bdd8bf transparent
}

.department-button{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:6px;
    flex:0 0 auto;
    min-width:68px;
    padding:10px 11px;
    border:1px solid #dce8dd;
    border-radius:12px;
    background:linear-gradient(180deg,#fff,#f8fbf8);
    color:#526252;
    font-size:12px;
    font-weight:800;
    cursor:pointer;
    transition:background .2s ease,color .2s ease,border-color .2s ease,transform .2s ease,box-shadow .2s ease
}

.department-button:hover{
    transform:translateY(-2px);
    background:#f0f9f0;
    color:#145214;
    border-color:#a9d1ad;
    box-shadow:0 6px 14px #14521412
}

.department-button.active{
    color:#fff;
    background:linear-gradient(135deg,#145214,#2c8b37);
    border-color:#145214;
    box-shadow:0 7px 16px #14521430
}

.department-button-label{
    display:flex;
    align-items:center;
    gap:6px
}

.department-button-label i{
    color:#6a9a6a;
    text-align:center
}

.department-button.active .department-button-label i{
    color:#d9fdd9
}

.department-count{
    min-width:19px;
    padding:2px 5px;
    border-radius:999px;
    background:#e8f1e8;
    color:#557355;
    text-align:center;
    font-size:9px;
    font-weight:850
}

.department-button.active .department-count{
    background:#ffffff30;
    color:#fff
}

.main{
    margin-left:260px;
    padding:24px;
    width:calc(100% - 260px)
}

.header{
    background:#fff;
    padding:18px;
    border-radius:14px;
    display:flex;
    justify-content:space-between;
    align-items:center;
    margin-bottom:18px;
    box-shadow:0 6px 18px #1018280a
}

.header h1{
    color:#145214;
    font-size:22px
}

.header p{
    color:#6b7280;
    font-size:13px;
    margin-top:6px
}

.live-clock{
    color:#145214;
    font-weight:800;
    margin-top:7px
}

.ojt-status{
    display:inline-flex;
    align-items:center;
    gap:8px;
    padding:8px 13px;
    border-radius:999px;
    font-size:12px;
    font-weight:800;
    margin-top:9px
}

.ojt-status.active{
    background:#dcfce7;
    color:#166534
}

.ojt-status.inactive{
    background:#fee2e2;
    color:#991b1b
}

.dot{
    width:9px;
    height:9px;
    border-radius:50%;
    background:currentColor
}

.cards{
    display:grid;
    grid-template-columns:repeat(4,minmax(180px,1fr));
    gap:16px;
    margin-bottom:18px
}

.card{
    background:#fff;
    padding:19px;
    border-radius:14px;
    box-shadow:0 8px 24px #1018280a;
    position:relative;
    overflow:hidden
}

.card:before{
    content:"";
    position:absolute;
    left:0;
    top:0;
    width:100%;
    height:5px;
    background:linear-gradient(90deg,#145214,#39b54a)
}

.card h3{
    color:#145214;
    font-size:13px;
    margin-bottom:8px
}

.card p{
    font-size:29px;
    font-weight:900
}

/* =========================================================
   MAP
========================================================= */

.map-card{
    background:#fff;
    padding:14px;
    border-radius:14px;
    box-shadow:0 8px 24px #1018280a;
    margin-bottom:18px
}

.map-head{
    display:flex;
    justify-content:space-between;
    align-items:center;
    margin-bottom:10px
}

.map-head h2{
    font-size:16px;
    color:#145214
}

.map-actions{
    display:flex;
    gap:8px;
    flex-wrap:wrap
}

.map-btn{
    border:0;
    border-radius:9px;
    padding:9px 12px;
    background:#145214;
    color:#fff;
    font-weight:800;
    cursor:pointer;
    transition:.2s
}

.map-btn:hover{
    background:#1f7a1f;
    transform:translateY(-1px)
}

.map-btn.secondary{
    background:#334155
}

.map-btn.requested{
    background:#16a34a
}

.map-btn:disabled{
    opacity:.55;
    cursor:not-allowed;
    transform:none
}

.map-wrap{
    position:relative
}

.map{
    width:100%;
    height:500px;
    border-radius:12px;
    overflow:hidden
}

.legend{
    display:flex;
    gap:15px;
    flex-wrap:wrap;
    margin-top:10px;
    color:#64748b;
    font-size:12px
}

.legend span{
    display:inline-flex;
    align-items:center;
    gap:5px
}

.legend i{
    width:10px;
    height:10px;
    border-radius:50%;
    display:inline-block
}

/* =========================================================
   SEARCH
========================================================= */

.search-row{
    display:grid;
    grid-template-columns:minmax(0, 1fr) minmax(260px, 300px);
    align-items:center;
    gap:14px;
    margin:0 0 18px;
    padding:10px 12px;
    border:1px solid #e4ebe5;
    border-radius:16px;
    background:linear-gradient(135deg,#fff,#f8fbf8);
    box-shadow:0 5px 18px rgba(15,23,42,.04)
}

.search-control{
    display:flex;
    align-items:center;
    gap:6px;
    flex:0 1 auto;
    min-width:0;
    width:100%;
    max-width:300px;
    justify-self:end;
}

.sort-dropdown{
    position:relative;
    flex:0 0 100px;
}

.sort-trigger{
    width:100%;
    min-height:42px;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:8px;
    padding:10px 12px;
    border:1px solid #cfe8cf;
    border-radius:10px;
    background:#eaf6ea;
    color:#145214;
    font-size:12px;
    font-weight:900;
    cursor:pointer;
    transition:background .2s ease,border-color .2s ease,box-shadow .2s ease,transform .2s ease;
}

.sort-trigger:hover,
.sort-trigger:focus-visible{
    border-color:#39b54a;
    background:#dff1df;
    box-shadow:0 7px 16px rgba(20,82,20,.12);
    outline:none;
}

.sort-trigger:active{
    transform:scale(.97);
}

.sort-trigger[aria-expanded="true"]{
    border-radius:10px 10px 0 0;
    box-shadow:none;
}

.sort-options{
    position:absolute;
    z-index:30;
    top:calc(100% - 1px);
    left:0;
    right:0;
    padding:5px;
    border:1px solid #cfe8cf;
    border-top:0;
    border-radius:0 0 10px 10px;
    background:#fff;
    box-shadow:0 10px 24px rgba(16,24,40,.14);
}

.sort-options[hidden]{
    display:none;
}

.sort-option{
    width:100%;
    padding:10px;
    border:0;
    border-radius:7px;
    background:transparent;
    color:#145214;
    text-align:left;
    font-size:12px;
    font-weight:800;
    cursor:pointer;
}

.sort-option:hover,
.sort-option:focus-visible{
    background:#eaf6ea;
    outline:none;
}

.search-wrap{
    position:relative;
    flex:1;
    min-width:0;
}

.search{
    width:100%;
    padding:12px 48px 12px 14px;
    border:1px solid #dfe5e1;
    border-radius:12px;
    outline:none;
    background:#fff;
    box-shadow:0 4px 12px rgba(15,23,42,.04);
    transition:border-color .2s ease, box-shadow .2s ease, transform .2s ease;
}

.search:focus{
    border-color:#145214;
    box-shadow:0 0 0 3px rgba(20,82,20,.12), 0 8px 22px rgba(20,82,20,.08);
    transform:translateY(-1px);
}

.search-btn{
    position:absolute;
    right:8px;
    top:50%;
    transform:translateY(-50%);
    border:0;
    background:#eaf7ea;
    color:#145214;
    border-radius:9px;
    min-width:42px;
    height:34px;
    display:inline-flex;
    align-items:center;
    justify-content:center;
    font-size:12px;
    font-weight:900;
    cursor:pointer;
    transition:transform .18s ease, box-shadow .18s ease, background .18s ease, color .18s ease;
    box-shadow:0 6px 16px rgba(20,82,20,.08);
}

.search-btn:hover{
    background:#145214;
    color:#fff;
    transform:translateY(-50%) scale(1.02);
    box-shadow:0 10px 22px rgba(20,82,20,.12);
}

.search-btn:active{
    transform:translateY(-50%) scale(0.98);
}

.search-btn.loading i{
    animation:spinRefresh .8s linear infinite;
}

.refresh-btn{
    border:0;
    background:#eaf7ea;
    color:#145214;
    border-radius:9px;
    padding:9px 12px;
    font-size:11px;
    font-weight:900;
    letter-spacing:.02em;
    cursor:pointer;
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:8px;
    min-width:96px;
    transition:transform .18s ease, box-shadow .18s ease, border-color .18s ease, background .18s ease, color .18s ease;
    box-shadow:0 6px 16px rgba(20,82,20,.08);
}

.refresh-btn:hover{
    background:#145214;
    color:#fff;
    transform:translateY(-1px);
    box-shadow:0 10px 22px rgba(20,82,20,.12);
}

.refresh-btn:active{
    transform:translateY(0);
}

.refresh-btn i,
.search-btn i{
    font-size:13px;
}

.refresh-btn.loading{
    pointer-events:none;
    opacity:.9;
}

.refresh-btn.loading i{
    animation:spinRefresh .8s linear infinite;
}

@keyframes spinRefresh{
    from{transform:rotate(0deg)}
    to{transform:rotate(360deg)}
}

/* =========================================================
   STUDENT EXPANDABLE LIST
========================================================= */

.student-list{
    display:flex;
    flex-direction:column;
    gap:12px;
    margin-bottom:18px
}

.student-item{
    background:#fff;
    border-radius:14px;
    box-shadow:0 8px 24px #1018280a;
    border:1px solid #e1e8e2;
    overflow:hidden;
    transition:.25s
}

.student-item:hover{
    border-color:#b7d8b7;
    box-shadow:0 10px 28px #10182818
}

.student-item.open{
    border:2px solid #145214
}

.student-summary{
    min-height:82px;
    padding:13px 15px;
    display:flex;
    align-items:flex-start;
    gap:13px;
    cursor:pointer;
    user-select:none
}

.student-summary:hover{
    background:#f7fff7
}

.student-arrow{
    width:34px;
    height:34px;
    min-width:34px;
    border-radius:50%;
    background:#eaf7ea;
    color:#145214;
    display:flex;
    align-items:center;
    justify-content:center;
    transition:.25s
}

.student-item.open .student-arrow{
    background:#145214;
    color:#fff;
    transform:rotate(90deg)
}

.student-avatar{
    width:48px;
    height:48px;
    min-width:48px;
    border-radius:50%;
    background:#eaf6ea;
    color:#145214;
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:19px;
    font-weight:900;
    border:2px solid #d5e9d5
}

.student-main-info{
    flex:1;
    min-width:180px;
    display:flex;
    flex-direction:column;
    justify-content:center;
    align-items:flex-start;
    min-height:54px;
}

.student-name{
    color:#145214;
    font-size:15px;
    font-weight:900;
    margin-bottom:5px;
    line-height:1.3;
}

.student-meta{
    color:#64748b;
    font-size:12px;
    display:flex;
    gap:9px;
    flex-wrap:wrap;
    align-items:center;
    row-gap:5px;
}

.student-meta i{
    color:#145214;
    margin-right:3px
}

.student-company{
    color:#334155;
    font-weight:800
}

.student-top-status{
    display:flex;
    align-items:center;
    gap:6px;
    flex-wrap:wrap;
    justify-content:flex-end
}

.student-actions{
    display:flex;
    align-items:center;
    justify-content:flex-end;
    gap:6px;
    flex-wrap:wrap;
    min-width:330px
}

.student-actions .map-btn{
    white-space:nowrap
}

/* =========================================================
   EXPANDED DETAILS
========================================================= */

.student-details{
    display:none;
    border-top:1px solid #e5ebe6;
    background:#fbfffb;
    padding:16px
}

.student-item.open .student-details{
    display:block;
    animation:slideDown .25s ease
}

@keyframes slideDown{
    from{
        opacity:0;
        transform:translateY(-8px)
    }
    to{
        opacity:1;
        transform:translateY(0)
    }
}

.student-detail-grid{
    display:grid;
    grid-template-columns:repeat(4,minmax(150px,1fr));
    gap:10px;
    margin-bottom:15px
}

.detail-box{
    background:#fff;
    border:1px solid #e4ebe5;
    border-radius:10px;
    padding:11px 13px
}

.detail-label{
    color:#64748b;
    font-size:10px;
    font-weight:800;
    text-transform:uppercase;
    margin-bottom:5px
}

.detail-value{
    color:#0f172a;
    font-size:13px;
    font-weight:800;
    word-break:break-word
}
.detail-subtext{
    display:block;
    margin-top:5px;
    color:#64748b;
    font-size:10px;
    font-weight:600;
    line-height:1.4
}
.detail-value a{
    color:#145214;
    text-decoration:underline;
    text-underline-offset:2px
}

.student-map-title{
    color:#145214;
    font-size:14px;
    font-weight:900;
    margin-bottom:8px
}

/*
   The existing Leaflet map is physically moved into this
   container when a student is opened.
*/
.inline-map-host{
    width:100%;
    margin-top:12px
}

.inline-map-host .map{
    width:100%;
    height:430px;
    border-radius:12px;
    overflow:hidden
}

/* =========================================================
   BADGES / MODAL / TOAST
========================================================= */

.small{
    font-size:11px;
    color:#64748b;
    margin-top:3px
}

.badge{
    display:inline-block;
    padding:6px 9px;
    border-radius:999px;
    font-size:11px;
    font-weight:800;
    white-space:nowrap
}

.inside{
    background:#dcfce7;
    color:#166534
}

.outside{
    background:#fee2e2;
    color:#991b1b
}

.allowed{
    background:#cffafe;
    color:#155e75
}

.disabled{
    background:#e2e8f0;
    color:#475569
}

.live{
    background:#dcfce7;
    color:#166534
}

.stopped{
    background:#e2e8f0;
    color:#475569
}

.pending{
    background:#fff7ed;
    color:#9a3412
}

.toast{
    position:fixed;
    right:25px;
    bottom:25px;
    z-index:9999;
    background:#145214;
    color:#fff;
    padding:13px 18px;
    border-radius:12px;
    box-shadow:0 12px 30px #0004;
    display:none;
    font-weight:800
}

.toast.error{
    background:#b91c1c
}

.modal{
    position:fixed;
    inset:0;
    background:#0008;
    z-index:5000;
    display:none;
    align-items:center;
    justify-content:center;
    padding:20px
}

.modal.show{
    display:flex
}

.modal-box{
    width:min(560px,100%);
    background:#fff;
    border-radius:18px;
    padding:24px;
    box-shadow:0 25px 70px #0005
}

.modal-box h3{
    color:#145214;
    margin-bottom:8px
}

.modal-box p{
    color:#64748b;
    line-height:1.6
}

.history-list{
    max-height:330px;
    overflow:auto;
    margin-top:15px
}

.history-item{
    padding:10px;
    border-bottom:1px solid #eef2f0;
    font-size:12px
}

.history-item strong{
    color:#145214
}

.close-btn{
    float:right;
    border:0;
    background:#e2e8f0;
    border-radius:8px;
    padding:7px 10px;
    cursor:pointer
}

.empty{
    padding:35px;
    text-align:center;
    color:#64748b;
    background:#fff;
    border-radius:14px
}

/* =========================================================
   RESPONSIVE
========================================================= */

@media(max-width:1100px){
    .cards{
        grid-template-columns:repeat(2,1fr)
    }

    .student-detail-grid{
        grid-template-columns:repeat(2,1fr)
    }

    .student-actions{
        min-width:260px
    }
}

@media(max-width:800px){
    .sidebar{
        width:210px
    }

    .main{
        margin-left:210px;
        width:calc(100% - 210px);
        padding:12px
    }

    .search-row{
        align-items:stretch;
        flex-direction:column
    }

    .search-control{
        flex:0 1 auto;
        width:100%;
        min-width:0;
        max-width:none;
        justify-self:stretch
    }

    .department-buttons{
        width:100%
    }

    .header{
        flex-direction:column;
        align-items:flex-start;
        gap:8px
    }

    .map{
        height:420px
    }

    .student-summary{
        flex-wrap:wrap
    }

    .student-main-info{
        min-width:calc(100% - 105px)
    }

    .student-top-status{
        margin-left:47px;
        justify-content:flex-start
    }

    .student-actions{
        width:100%;
        min-width:0;
        justify-content:flex-end;
        padding-left:47px
    }
}

@media(max-width:560px){
    .sidebar{
        position:static;
        width:100%;
        height:auto
    }

    .department-buttons{
        flex-direction:row;
        overflow-x:auto;
        padding:1px 1px 5px
    }

    .department-button{
        width:auto;
        min-width:max-content;
        justify-content:flex-start
    }

    .main{
        margin-left:0;
        width:100%
    }

    .cards{
        grid-template-columns:1fr
    }

    .map-actions{
        width:100%
    }

    .map-btn{
        flex:1
    }

    .student-detail-grid{
        grid-template-columns:1fr
    }

    .student-summary{
        padding:12px
    }

    .student-avatar{
        width:42px;
        height:42px;
        min-width:42px
    }

    .student-actions{
        padding-left:0;
        justify-content:stretch
    }

    .student-actions .map-btn{
        flex:1;
        font-size:11px;
        padding:8px 6px
    }

    .inline-map-host .map{
        height:350px
    }
}

/* =========================================================
   PER-STUDENT MAP + FRIENDLY ACTION BUTTONS
========================================================= */
.student-actions{
    min-width:390px;
    gap:8px;
}
.action-btn,
.map-center-btn{
    border:0;
    border-radius:9px;
    min-height:40px;
    padding:9px 12px;
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:7px;
    font-size:11px;
    font-weight:900;
    cursor:pointer;
    transition:transform .18s ease, box-shadow .18s ease, background .18s ease, color .18s ease, opacity .18s ease;
    white-space:nowrap;
    box-shadow:0 6px 16px rgba(20,82,20,.08);
}
.action-btn{text-decoration:none}
.action-btn i{font-size:14px}
.action-btn:hover:not(:disabled),
.map-center-btn:hover{
    transform:translateY(-1px);
    box-shadow:0 10px 22px rgba(20,82,20,.12);
}
.action-btn:active:not(:disabled),
.map-center-btn:active{transform:translateY(0)}
.compass-btn,
.map-center-btn{background:#eaf7ea;color:#145214}
.compass-btn:hover:not(:disabled),
.map-center-btn:hover{background:#145214;color:#fff}
.history-btn{background:#eaf7ea;color:#145214}
.history-btn:hover:not(:disabled){background:#145214;color:#fff}
.action-btn.loading{pointer-events:none}
.student-map-panel{
    background:#fff;
    border:1px solid #dce8df;
    border-radius:14px;
    padding:12px;
    box-shadow:0 5px 18px #1018280a;
}
.student-map-head{
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:12px;
    margin-bottom:10px;
}
.student-map-head-text{
    flex:1;
    min-width:0;
}
.student-map-head-right{
    display:flex;
    align-items:center;
    justify-content:flex-end;
    gap:8px;
    flex-wrap:wrap;
    margin-left:auto;
}
.student-map-actions{
    display:flex;
    align-items:center;
    justify-content:flex-end;
    gap:8px;
    flex-wrap:wrap;
}
.student-map-title{
    color:#145214;
    font-size:14px;
    font-weight:900;
}
.student-map-title i{margin-right:6px}
.student-map-subtitle{
    color:#64748b;
    font-size:11px;
    margin-top:3px;
}
.student-map-container{
    width:100%;
    height:420px;
    border-radius:11px;
    overflow:hidden;
    background:#e8eef0;
}
.map-center-btn{
    border:0;
    background:#eaf7ea;
    color:#145214;
    border-radius:9px;
    padding:9px 12px;
    font-size:11px;
    font-weight:900;
    cursor:pointer;
    transition:transform .18s ease, box-shadow .18s ease, background .18s ease, color .18s ease;
    box-shadow:0 6px 16px rgba(20,82,20,.08);
}
.map-center-btn:hover{
    background:#145214;
    color:#fff;
    transform:translateY(-1px);
    box-shadow:0 10px 22px rgba(20,82,20,.12);
}
.map-live-status{
    margin-top:8px;
    border-radius:9px;
    padding:9px 11px;
    font-size:11px;
    font-weight:800;
}
.map-live-status.online{background:#dcfce7;color:#166534}
.map-live-status.waiting{background:#fff7ed;color:#9a3412}
.map-legend-inline{
    display:flex;
    gap:14px;
    flex-wrap:wrap;
    margin-top:9px;
    color:#64748b;
    font-size:10px;
    font-weight:700;
}
.map-legend-inline span{display:inline-flex;align-items:center;gap:5px}
.legend-dot{width:10px;height:10px;border-radius:50%;display:inline-block}
.student-dot{background:#145214;border:2px solid #fff;box-shadow:0 0 0 1px #145214}
.company-dot{background:#ef4444;border-radius:3px}
.legend-radius{width:11px;height:11px;border-radius:50%;border:2px solid #145214;display:inline-block}
.mini-pulse{
    width:7px;height:7px;border-radius:50%;background:currentColor;
    display:inline-block;box-shadow:0 0 0 0 currentColor;
    animation:miniPulse 1.5s infinite;
}
@keyframes miniPulse{
    0%{box-shadow:0 0 0 0 #16653455}
    70%{box-shadow:0 0 0 6px #16653400}
    100%{box-shadow:0 0 0 0 #16653400}
}
@media(max-width:1100px){
    .student-actions{min-width:300px}
    .action-btn{padding:8px 9px}
    .action-btn span{font-size:11px}
}
@media(max-width:800px){
    .student-actions{min-width:0;width:100%;justify-content:flex-end;padding-left:47px}
    .student-map-head{align-items:flex-start;flex-direction:column}
    .map-center-btn{width:100%}
    .student-map-container{height:380px}
}
@media(max-width:560px){
    .student-actions{padding-left:0;display:grid;grid-template-columns:1fr 1fr 1fr}
    .action-btn{width:100%;padding:8px 5px}
    .action-btn span{font-size:10px}
    .student-map-container{height:350px}
}
</style>
</head>

<body>

<?php include __DIR__ . '/adviser_sidebar.php'; ?>

<main class="main">

<div class="header">
    <div>
        <h1>OJT Real-Time Geo Location Monitoring</h1>
        <p>
            View live location for deployed students who have shared it
            with your department during OJT hours.
        </p>
    </div>
</div>

<!-- =========================================================
     STUDENT SEARCH
========================================================= -->

<div class="search-row">
    <div class="department-buttons" id="departmentButtons" aria-label="Filter students by department"></div>
    <div class="search-control">
        <div class="search-wrap">
            <input
                class="search"
                id="searchInput"
                type="text"
                placeholder="Search student, ID, department or company..."
            >
            <button type="button" class="search-btn" id="searchBtn" title="Search students" aria-label="Search students">
                <i class="fa-solid fa-magnifying-glass"></i>
            </button>
        </div>
        <div class="sort-dropdown">
            <button
                type="button"
                id="sortButton"
                class="sort-trigger"
                aria-haspopup="true"
                aria-expanded="false"
                aria-controls="studentSortOptions"
            >
                Sort
                <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
            </button>
            <div
                id="studentSortOptions"
                class="sort-options"
                role="group"
                aria-label="Sort students"
                hidden
            >
                <button type="button" class="sort-option" data-sort-mode="newest">From Newest User</button>
                <button type="button" class="sort-option" data-sort-mode="az">A-Z</button>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================
     EXPANDABLE STUDENT LIST
========================================================= -->

<div class="student-list" id="studentList"></div>

</main>

<div class="modal"
     id="historyModal"
     onclick="closeHistoryOutside(event)">

    <div class="modal-box">

        <button class="close-btn"
                type="button"
                onclick="closeHistory()">
            ✕
        </button>

        <h3>Location History</h3>

        <p id="historyStudent"></p>

        <div class="history-list"
             id="historyList"></div>

    </div>

</div>

<div class="toast" id="toast"></div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

<script>
let studentsData =
<?= json_encode(
    $rows,
    JSON_UNESCAPED_UNICODE|
    JSON_UNESCAPED_SLASHES|
    JSON_HEX_TAG|
    JSON_HEX_AMP|
    JSON_HEX_APOS|
    JSON_HEX_QUOT
) ?>;

const GEOFENCE = <?= GEOFENCE_RADIUS_METERS ?>;
let studentMaps = {};
let selectedStudentId = null;
let refreshing = false;
let openStudentMongoId = null;
let priorStatusMap = new Map();
let selectedDepartment = '*';
let studentSortMode = 'newest';

function esc(v){
    return String(v ?? '')
        .replace(/&/g,'&amp;')
        .replace(/</g,'&lt;')
        .replace(/>/g,'&gt;')
        .replace(/"/g,'&quot;')
        .replace(/'/g,'&#39;');
}

function validCoordinatePair(latitude, longitude){
    if(latitude===null||latitude===undefined||latitude===''||
       longitude===null||longitude===undefined||longitude===''){
        return null;
    }

    const lat=Number(latitude);
    const lng=Number(longitude);
    if(!Number.isFinite(lat)||!Number.isFinite(lng)||
       lat < -90||lat > 90||lng < -180||lng > 180){
        return null;
    }

    return {lat,lng};
}

function distanceBetweenPositions(first, second){
    if(!first||!second) return null;

    const radians=value=>value*Math.PI/180;
    const deltaLatitude=radians(second.lat-first.lat);
    const deltaLongitude=radians(second.lng-first.lng);
    const a=Math.sin(deltaLatitude/2)**2+
        Math.cos(radians(first.lat))*Math.cos(radians(second.lat))*
        Math.sin(deltaLongitude/2)**2;

    return 6371000*2*Math.atan2(Math.sqrt(a),Math.sqrt(Math.max(0,1-a)));
}

function formatDistance(distance){
    if(!Number.isFinite(distance)) return 'N/A';
    return distance>=1000
        ? `${(distance/1000).toFixed(2)} km`
        : `${distance.toFixed(1)} m`;
}

function companyMapUrl(companyName, coordinates){
    const query=coordinates
        ? `${coordinates.lat},${coordinates.lng}`
        : String(companyName||'').trim();
    return query
        ? `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(query)}`
        : '';
}

function showToast(msg,error=false){
    const t=document.getElementById('toast');
    t.textContent=msg;
    t.className='toast'+(error?' error':'');
    t.style.display='block';
    clearTimeout(window.__toast);
    window.__toast=setTimeout(()=>t.style.display='none',3500);
}

function inHours(){
    const parts=new Intl.DateTimeFormat('en-US',{
        timeZone:'Asia/Manila',hour:'2-digit',minute:'2-digit',hour12:false
    }).formatToParts(new Date());
    let h=0,m=0;
    parts.forEach(p=>{
        if(p.type==='hour') h=+p.value;
        if(p.type==='minute') m=+p.value;
    });
    return h>=8 && h<17;
}

function updateClock(){
    const clock=document.getElementById('clock');
    const box=document.getElementById('ojtStatus');
    const txt=document.getElementById('ojtStatusText');
    if(clock){
        clock.textContent=new Date().toLocaleString('en-PH',{timeZone:'Asia/Manila'});
    }
    if(box && txt){
        if(inHours()){
            box.className='ojt-status active';
            txt.textContent='LIVE TRACKING WINDOW • 8:00 AM – 5:00 PM';
        }else{
            box.className='ojt-status inactive';
            txt.textContent='TRACKING CLOSED • OJT hours are 8:00 AM – 5:00 PM';
        }
    }
}

function studentIcon(){
    return L.divIcon({
        className:'',
        html:'<div style="width:22px;height:22px;border-radius:50%;background:#145214;border:4px solid white;box-shadow:0 0 0 5px #39b54a55"></div>',
        iconSize:[22,22],iconAnchor:[11,11]
    });
}

function companyIcon(){
    return L.divIcon({
        className:'',
        html:'<div style="width:22px;height:22px;border-radius:6px;background:#ef4444;border:3px solid white;box-shadow:0 2px 7px #0004"></div>',
        iconSize:[22,22],iconAnchor:[11,11]
    });
}

function getStudentByMongoId(id){
    return studentsData.find(r=>String(r.mongo_id||r.id)===String(id));
}

function getMapKey(r){
    return String(r.mongo_id||r.id||r.student_id);
}

function destroyStudentMap(key){
    if(studentMaps[key]){
        try{ studentMaps[key].remove(); }catch(e){}
        delete studentMaps[key];
    }
}

function createStudentMap(i){
    const r=studentsData[i];
    if(!r) return null;

    const key=getMapKey(r);
    const host=document.getElementById('student-map-'+i);
    if(!host) return null;

    if(studentMaps[key]){
        setTimeout(()=>studentMaps[key].invalidateSize(),80);
        updateStudentMap(i);
        return studentMaps[key];
    }

    const studentPosition=validCoordinatePair(r.student_lat,r.student_lng);
    const companyPosition=validCoordinatePair(r.company_lat,r.company_lng);

    let center=[14.5995,120.9842];
    let zoom=11;
    if(companyPosition){
        center=[companyPosition.lat,companyPosition.lng]; zoom=17;
    }else if(studentPosition){
        center=[studentPosition.lat,studentPosition.lng]; zoom=18;
    }

    const m=L.map(host,{zoomControl:true,scrollWheelZoom:true}).setView(center,zoom);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{
        attribution:'© OpenStreetMap'
    }).addTo(m);

    studentMaps[key]={
        map:m,
        studentMarker:null,
        companyMarker:null,
        circle:null,
        distanceLine:null
    };
    updateStudentMap(i);

    setTimeout(()=>m.invalidateSize(),100);
    return studentMaps[key];
}

function updateStudentMap(i){
    const r=studentsData[i];
    if(!r) return;

    const key=getMapKey(r);
    const obj=studentMaps[key];
    if(!obj) return;

    const m=obj.map;
    const studentPosition=validCoordinatePair(r.student_lat,r.student_lng);
    const companyPosition=validCoordinatePair(r.company_lat,r.company_lng);
    const distance=distanceBetweenPositions(studentPosition,companyPosition);

    if(obj.studentMarker){ m.removeLayer(obj.studentMarker); obj.studentMarker=null; }
    if(obj.companyMarker){ m.removeLayer(obj.companyMarker); obj.companyMarker=null; }
    if(obj.circle){ m.removeLayer(obj.circle); obj.circle=null; }
    if(obj.distanceLine){ m.removeLayer(obj.distanceLine); obj.distanceLine=null; }

    const points=[];

    if(studentPosition&&companyPosition){
        obj.distanceLine=L.polyline([
            [companyPosition.lat,companyPosition.lng],
            [studentPosition.lat,studentPosition.lng]
        ],{
            color:'#2563eb',
            weight:4,
            opacity:.85,
            dashArray:'8 8'
        }).addTo(m);
        obj.distanceLine.bindTooltip(
            `Direct distance: ${formatDistance(distance)}`,
            {sticky:true}
        );
    }

    if(companyPosition){
        const clat=companyPosition.lat;
        const clng=companyPosition.lng;
        const mapsUrl=companyMapUrl(r.company_name,companyPosition);
        obj.companyMarker=L.marker([clat,clng],{icon:companyIcon()}).addTo(m);
        obj.companyMarker.bindPopup(`
            <div style="min-width:200px">
                <strong style="color:#145214">OJT Company</strong><br>
                ${esc(r.company_name||'OJT Company')}<br><br>
                Latitude: ${clat.toFixed(6)}<br>
                Longitude: ${clng.toFixed(6)}<br><br>
                Student distance: ${formatDistance(distance)}<br><br>
                <a href="${esc(mapsUrl)}" target="_blank" rel="noopener noreferrer">Open company location in Maps</a>
            </div>
        `);
        obj.circle=L.circle([clat,clng],{
            radius:GEOFENCE,color:'#145214',fillColor:'#39b54a',fillOpacity:.12
        }).addTo(m);
        points.push([clat,clng]);
    }

    if(studentPosition){
        const lat=studentPosition.lat;
        const lng=studentPosition.lng;
        const inside=distance!==null&&distance<=GEOFENCE;
        const status=!companyPosition
            ? 'Company GPS unavailable'
            : inside
                ? 'Inside 50m Geofence'
                : 'Outside 50m Geofence';
        obj.studentMarker=L.marker([lat,lng],{icon:studentIcon()}).addTo(m);
        obj.studentMarker.bindPopup(`
            <div style="min-width:235px">
                <h3 style="color:#145214;margin-bottom:6px">${esc(r.name)}</h3>
                <div><b>ID:</b> ${esc(r.student_id)}</div>
                <div><b>Department:</b> ${esc(r.department)}</div>
                <div><b>Company:</b> ${esc(r.company_name||'No company')}</div>
                <div><b>Location:</b> ${lat.toFixed(6)}, ${lng.toFixed(6)}</div>
                <div><b>Distance to company:</b> ${formatDistance(distance)}</div>
                <div style="margin-top:5px;color:${inside?'#047857':'#b91c1c'};font-weight:800">${status}</div>
                <div style="margin-top:6px;color:#64748b;font-size:11px">${esc(r.last_location_update)}</div>
            </div>
        `);
        points.push([lat,lng]);
    }

    if(points.length===2){
        const group=L.featureGroup([
            obj.studentMarker,obj.companyMarker
        ].filter(Boolean));
        m.fitBounds(group.getBounds(),{padding:[35,35],maxZoom:18});
    }else if(points.length===1){
        m.setView(points[0],17);
    }

    const statusEl=document.getElementById('map-status-'+i);
    if(statusEl){
        if(studentPosition){
            const companyDistance=companyPosition
                ? ` • ${formatDistance(distance)} from company`
                : ' • Company GPS unavailable';
            statusEl.innerHTML=`<i class="fa-solid fa-location-dot"></i> Live location: ${studentPosition.lat.toFixed(6)}, ${studentPosition.lng.toFixed(6)}${companyDistance} • ${esc(r.last_location_update)}`;
            statusEl.className='map-live-status '+(r.tracking_active?'online':'waiting');
        }else{
            statusEl.innerHTML='<i class="fa-solid fa-location-crosshairs"></i> Waiting for the student to share their current location.';
            statusEl.className='map-live-status waiting';
        }
    }
}

function autoSelectTrackedStudent(){
    if(openStudentMongoId) return;

    const liveStudent = studentsData.find(r => {
        const hasTracking = !!r.tracking_active;
        const hasCoords = validCoordinatePair(r.student_lat,r.student_lng)!==null;
        return hasTracking && hasCoords;
    });

    if(!liveStudent) return;

    openStudentMongoId = getMapKey(liveStudent);
    const idx = studentsData.indexOf(liveStudent);
    if(idx >= 0){
        selectedStudentId = idx;
        setTimeout(() => {
            const item = document.querySelector(`.student-item[data-index="${idx}"]`);
            if(item){ item.classList.add('open'); }
            createStudentMap(idx);
            focusStudentMap(idx);
        }, 120);
    }
}

function renderDepartmentButtons(){
    const container=document.getElementById('departmentButtons');
    if(!container) return;

    const counts=new Map();
    studentsData.forEach(student=>{
        const department=String(student.department||'').trim().toUpperCase();
        if(department) counts.set(department,(counts.get(department)||0)+1);
    });
    const departments=Array.from(counts.keys()).sort();

    const buttons=[
        {key:'*',label:'All',count:studentsData.length,icon:'fa-users'},
        ...departments.map(department=>({
            key:department,
            label:department,
            count:counts.get(department),
            icon:'fa-building-columns'
        }))
    ];

    container.innerHTML=buttons.map(department=>`
        <button
            class="department-button ${selectedDepartment===department.key?'active':''}"
            type="button"
            data-department="${esc(department.key)}"
            aria-pressed="${selectedDepartment===department.key?'true':'false'}"
            title="${esc(department.label)}"
        >
            <span class="department-button-label">
                <i class="fa-solid ${department.icon}" aria-hidden="true"></i>
                <span>${esc(department.label)}</span>
            </span>
            <span class="department-count">${department.count}</span>
        </button>
    `).join('');

    container.querySelectorAll('.department-button').forEach(button=>{
        button.addEventListener('click',()=>{
            selectedDepartment=button.dataset.department??'*';
            openStudentMongoId=null;
            Object.keys(studentMaps).forEach(key=>destroyStudentMap(key));
            renderStudentList();
        });
    });
}

function renderStudentList(){
    const list=document.getElementById('studentList');
    const q=document.getElementById('searchInput').value.toLowerCase().trim();
    renderDepartmentButtons();
    const filtered=studentsData.filter(r=>{
        const department=String(r.department||'').trim().toUpperCase();
        if(selectedDepartment!=='*'&&department!==selectedDepartment) return false;
        const text=(String(r.name||'')+' '+String(r.student_id||'')+' '+String(r.department||'')+' '+String(r.company_name||'')).toLowerCase();
        return !q||text.includes(q);
    });
    filtered.sort((first,second)=>{
        if(studentSortMode==='az'){
            return String(first.name||'').localeCompare(
                String(second.name||''),
                undefined,
                {sensitivity:'base'}
            );
        }
        return studentsData.indexOf(first)-studentsData.indexOf(second);
    });

    if(!filtered.length){
        list.innerHTML='<div class="empty"><i class="fa-solid fa-user-slash"></i><br><br>No students match this department and search.</div>';
        return;
    }

    list.innerHTML=filtered.map(r=>{
        const i=studentsData.indexOf(r);
        const key=getMapKey(r);
        const companyPosition=validCoordinatePair(r.company_lat,r.company_lng);
        const studentPosition=validCoordinatePair(r.student_lat,r.student_lng);
        const studentCompanyDistance=distanceBetweenPositions(studentPosition,companyPosition);
        const companyMapsUrl=companyMapUrl(r.company_name,companyPosition);
        const firstLetter=String(r.name||'S').trim().charAt(0).toUpperCase();
        const status=!companyPosition
            ?'<span class="badge disabled">Company GPS unavailable</span>'
            :studentCompanyDistance!==null&&studentCompanyDistance<=GEOFENCE
                ?'<span class="badge inside">Inside</span>'
                :studentCompanyDistance!==null
                    ?'<span class="badge outside">Outside</span>'
                    :'<span class="badge disabled">N/A</span>';
        const tracking=r.tracking_active?'<span class="badge live"><span class="mini-pulse"></span> LIVE</span>':'<span class="badge stopped">STOPPED</span>';
        const shared='<span class="badge allowed">Shared with adviser</span>';
        const open=String(openStudentMongoId)===String(key);

        return `
        <div class="student-item ${open?'open':''}" data-index="${i}" data-key="${esc(key)}">
            <div class="student-summary" onclick="toggleStudent(${i})">
                <div class="student-arrow"><i class="fa-solid fa-chevron-right"></i></div>
                <div class="student-avatar">${esc(firstLetter)}</div>
                <div class="student-main-info">
                    <div class="student-name">${esc(r.name)}</div>
                    <div class="student-meta">
                        <span><i class="fa-solid fa-id-card"></i>${esc(r.student_id)}</span>
                        <span><i class="fa-solid fa-building-columns"></i>${esc(r.department||'No Department')}</span>
                        <span class="student-company"><i class="fa-solid fa-building"></i>${esc(r.company_name||'No Company')}</span>
                    </div>
                </div>
                <div class="student-top-status">${tracking}${shared}</div>
            </div>

            <div class="student-details">
                <div class="student-detail-grid">
                    <div class="detail-box"><div class="detail-label">Student Location</div><div class="detail-value">${studentPosition?esc(studentPosition.lat.toFixed(6)+', '+studentPosition.lng.toFixed(6)):'N/A'}</div></div>
                    <div class="detail-box"><div class="detail-label">Company Location</div><div class="detail-value">${companyPosition?`<a href="${esc(companyMapsUrl)}" target="_blank" rel="noopener noreferrer">${esc(companyPosition.lat.toFixed(6)+', '+companyPosition.lng.toFixed(6))} <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>`:r.company_name?`<a href="${esc(companyMapsUrl)}" target="_blank" rel="noopener noreferrer">Search ${esc(r.company_name)} in Maps <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>`:'GPS unavailable'}</div></div>
                    <div class="detail-box"><div class="detail-label">Distance to Company</div><div class="detail-value">${esc(formatDistance(studentCompanyDistance))}${studentCompanyDistance!==null?`<span class="detail-subtext">Direct distance between the latest student GPS and company pin</span>`:''}</div></div>
                    <div class="detail-box"><div class="detail-label">Location Status</div><div class="detail-value">${status}</div></div>
                    <div class="detail-box"><div class="detail-label">Location Sharing</div><div class="detail-value">${shared}</div></div>
                    <div class="detail-box"><div class="detail-label">Tracking</div><div class="detail-value">${tracking}</div></div>
                    <div class="detail-box"><div class="detail-label">Last Update</div><div class="detail-value">${esc(r.last_location_update)}</div></div>
                </div>

                <div class="student-map-panel">
                    <div class="student-map-head">
                        <div class="student-map-head-text">
                            <div class="student-map-title"><i class="fa-solid fa-map-location-dot"></i> Live Location Map</div>
                            <div class="student-map-subtitle">Student location and assigned OJT company</div>
                        </div>
                        <div class="student-map-head-right">
                            <div class="student-map-actions">
                                ${companyMapsUrl?`<a class="action-btn" href="${esc(companyMapsUrl)}" target="_blank" rel="noopener noreferrer" title="Open the assigned OJT company location in Maps">
                                    <i class="fa-solid fa-building"></i><span>Company Location</span>
                                </a>`:''}
                                <button class="action-btn compass-btn" type="button" title="Center the map on this student's current location" onclick="locateStudent(${i},event)">
                                    <i class="fa-solid fa-compass"></i><span>Compass</span>
                                </button>
                                <button class="action-btn history-btn" type="button" title="View this student's location history" onclick="showHistory(${i},event)">
                                    <i class="fa-solid fa-clock-rotate-left"></i><span>History</span>
                                </button>
                                <button type="button" class="refresh-btn map-refresh-btn" title="Refresh map data" onclick="refreshNow()">
                                    <i class="fa-solid fa-rotate-right"></i>
                                    <span>Refresh</span>
                                </button>
                            </div>
                            <button class="map-center-btn" type="button" title="Center map" onclick="locateStudent(${i},event)">
                                <i class="fa-solid fa-crosshairs"></i> Center Map
                            </button>
                        </div>
                    </div>
                    <div class="student-map-container" id="student-map-${i}"></div>
                    <div id="map-status-${i}" class="map-live-status waiting">
                        <i class="fa-solid fa-location-crosshairs"></i> Preparing live map...
                    </div>
                    <div class="map-legend-inline">
                        <span><i class="legend-dot student-dot"></i> Student</span>
                        <span><i class="legend-dot company-dot"></i> OJT Company</span>
                        <span><i class="legend-radius"></i> ${GEOFENCE}m geofence</span>
                    </div>
                </div>
            </div>
        </div>`;
    }).join('');

    if(openStudentMongoId){
        const openRow=studentsData.find(r=>getMapKey(r)===String(openStudentMongoId));
        if(openRow){
            const idx=studentsData.indexOf(openRow);
            setTimeout(()=>createStudentMap(idx),80);
        }
    } else {
        autoSelectTrackedStudent();
    }
}

function toggleStudent(i){
    const r=studentsData[i];
    if(!r) return;
    const key=getMapKey(r);
    const item=document.querySelector(`.student-item[data-index="${i}"]`);
    if(!item) return;

    const wasOpen=item.classList.contains('open');
    document.querySelectorAll('.student-item.open').forEach(el=>el.classList.remove('open'));

    if(wasOpen){
        openStudentMongoId=null;
        selectedStudentId=null;
        return;
    }

    openStudentMongoId=key;
    selectedStudentId=i;
    item.classList.add('open');

    setTimeout(()=>{
        createStudentMap(i);
        const obj=studentMaps[key];
        if(obj) obj.map.invalidateSize();
    },120);
}

function locateStudent(i,event=null){
    if(event) event.stopPropagation();
    const r=studentsData[i];
    if(!r) return;

    const item=document.querySelector(`.student-item[data-index="${i}"]`);
    if(item && !item.classList.contains('open')){
        openStudentMongoId=getMapKey(r);
        selectedStudentId=i;
        document.querySelectorAll('.student-item.open').forEach(el=>el.classList.remove('open'));
        item.classList.add('open');
        setTimeout(()=>focusStudentMap(i),180);
        return;
    }
    focusStudentMap(i);
}

function focusStudentMap(i){
    const r=studentsData[i];
    if(!r) return;
    const key=getMapKey(r);
    const position=validCoordinatePair(r.student_lat,r.student_lng);
    createStudentMap(i);
    const obj=studentMaps[key];
    if(!obj) return;
    obj.map.invalidateSize();

    if(position){
        obj.map.setView([position.lat,position.lng],18,{animate:true});
        if(obj.studentMarker) obj.studentMarker.openPopup();
        showToast('Map centered on '+r.name+'.');
    }else{
        showToast('No current location is available for '+r.name+'.',true);
    }
}

function buildStatusSummaryMap(rows){
    const map=new Map();
    rows.forEach((row)=>{
        const key=String(row.mongo_id||row.id||row.student_id||'');
        map.set(key, {
            tracking_active: !!row.tracking_active,
            name: row.name || 'Student'
        });
    });
    return map;
}

function showStatusChangeNotifications(oldMap, newMap){
    const notices=[];
    newMap.forEach((row, key)=>{
        const prev=oldMap.get(key);
        if(!prev) return;

        const prevActive = !!prev.tracking_active;
        const newActive = !!row.tracking_active;

        if(!prevActive && newActive){
            notices.push(`${row.name} is now live tracking.`);
        }
    });

    if(notices.length){
        const message = notices.slice(0, 2).join(' ');
        showToast(message);
    }
}

async function refreshNow(){
    if(refreshing) return;
    refreshing=true;
    const previousOpen=openStudentMongoId;
    const previousMap = buildStatusSummaryMap(studentsData);

    try{
        const res=await fetch('adviser_intern_monitoring.php?api=live&_='+Date.now(),{
            credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}
        });
        const data=await res.json();
        if(!res.ok||!data.success) throw new Error(data.message||'Live data unavailable.');

        studentsData=data.students||[];
        priorStatusMap = buildStatusSummaryMap(studentsData);

        const totalEl=document.getElementById('totalStudents');
        const trackingEl=document.getElementById('trackingStudents');
        const insideEl=document.getElementById('insideCompany');

        if(totalEl) totalEl.textContent=data.total||0;
        if(trackingEl) trackingEl.textContent=data.tracking||0;
        if(insideEl) insideEl.textContent=data.inside||0;

        showStatusChangeNotifications(previousMap, priorStatusMap);
        openStudentMongoId=previousOpen;
        Object.keys(studentMaps).forEach(k=>destroyStudentMap(k));
        renderStudentList();
        if(!openStudentMongoId){ autoSelectTrackedStudent(); }
    }catch(e){
        console.warn(e.message);
    }finally{
        refreshing=false;
    }
}

async function showHistory(i,event=null){
    if(event) event.stopPropagation();
    const r=studentsData[i];
    if(!r) return;

    document.getElementById('historyStudent').textContent=r.name+' • '+r.student_id;
    document.getElementById('historyModal').classList.add('show');
    const list=document.getElementById('historyList');
    list.innerHTML='<div class="empty"><i class="fa-solid fa-spinner fa-spin"></i><br><br>Loading location history...</div>';

    try{
        const p=new URLSearchParams({mongo_id:r.mongo_id||r.id||'',student_id:r.student_id||''});
        const d=await fetch('adviser_intern_monitoring.php?api=history&'+p.toString(),{cache:'no-store'}).then(x=>x.json());
        if(!d.success) throw new Error(d.message);
        list.innerHTML=d.history.length?d.history.map((x,n)=>`
            <div class="history-item">
                <strong><i class="fa-solid fa-location-dot"></i> #${n+1} • ${esc(x.timestamp)}</strong><br>
                Coordinates: ${x.latitude??'N/A'}, ${x.longitude??'N/A'}<br>
                Accuracy: ${x.accuracy!=null?Number(x.accuracy).toFixed(1)+' m':'N/A'}<br>
                Distance: ${x.distance_meters!=null?Number(x.distance_meters).toFixed(1)+' m':'N/A'} • ${x.inside_company?'Inside geofence':'Outside geofence'}
            </div>`).join(''):'<div class="empty">No tracking history found.</div>';
    }catch(e){
        list.innerHTML='<div class="empty">Unable to load history.</div>';
    }
}

function closeHistory(){ document.getElementById('historyModal').classList.remove('show'); }
function closeHistoryOutside(e){ if(e.target.id==='historyModal') closeHistory(); }

function applySearch(){
    const q=document.getElementById('searchInput').value.trim();
    /* Re-rendering keeps the accordion behavior clean and lets each result have its own map. */
    if(!q){ renderStudentList(); return; }
    renderStudentList();
}

document.getElementById('searchInput').addEventListener('input',applySearch);

window.refreshNow=refreshNow;
window.locateStudent=locateStudent;
window.toggleStudent=toggleStudent;
window.showHistory=showHistory;
window.closeHistory=closeHistory;
window.closeHistoryOutside=closeHistoryOutside;

const searchButton=document.getElementById('searchBtn');

if(searchButton){
    searchButton.addEventListener('click', () => {
        searchButton.classList.add('loading');
        setTimeout(() => {
            searchButton.classList.remove('loading');
            renderStudentList();
        }, 120);
    });
}

const sortButton=document.getElementById('sortButton');
const studentSortOptions=document.getElementById('studentSortOptions');

if(sortButton&&studentSortOptions){
    sortButton.addEventListener('click',()=>{
        const isOpen=sortButton.getAttribute('aria-expanded')==='true';
        sortButton.setAttribute('aria-expanded',String(!isOpen));
        studentSortOptions.hidden=isOpen;
    });

    studentSortOptions.querySelectorAll('[data-sort-mode]').forEach(option=>{
        option.addEventListener('click',()=>{
            studentSortMode=option.dataset.sortMode==='az'?'az':'newest';
            studentSortOptions.hidden=true;
            sortButton.setAttribute('aria-expanded','false');
            renderStudentList();
            sortButton.focus();
        });
    });

    document.addEventListener('click',event=>{
        if(!event.target.closest('.sort-dropdown')&&!studentSortOptions.hidden){
            studentSortOptions.hidden=true;
            sortButton.setAttribute('aria-expanded','false');
        }
    });

    sortButton.addEventListener('keydown',event=>{
        if(event.key==='Escape'&&!studentSortOptions.hidden){
            studentSortOptions.hidden=true;
            sortButton.setAttribute('aria-expanded','false');
        }
    });
}

document.getElementById('searchInput').addEventListener('keydown',event=>{
    if(event.key==='Enter'){
        event.preventDefault();
        searchButton?.click();
    }
});

const refreshButtons=document.querySelectorAll('.map-refresh-btn');
refreshButtons.forEach((refreshButton)=>{
    refreshButton.addEventListener('click', async () => {
        refreshButton.classList.add('loading');
        refreshButton.disabled=true;
        try{
            await refreshNow();
        } finally {
            refreshButton.classList.remove('loading');
            refreshButton.disabled=false;
        }
    });
});

setInterval(updateClock,1000);
updateClock();

window.addEventListener('load',()=>{
    priorStatusMap = buildStatusSummaryMap(studentsData);
    renderStudentList();
    if(!openStudentMongoId){ autoSelectTrackedStudent(); }
});
</script>

</body>
</html>
