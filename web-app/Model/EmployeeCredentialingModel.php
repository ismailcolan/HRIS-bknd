<?php

/** The EmployeeOffice model */
class EmployeeCredentialingModel extends AppModel
{

    static $dataAddons = array(), $dt = array("tbl" => "employee_credentialing", "key" => "ecID", "pfx" => "eo", "controller" => "");
    static $mainTblFields = array("ecAFID", "ecCID", "ecExpiredDate", "ecDueDate", "ecUploadedOn", "ecFileName", "ecActive");
    static $fldLbl = array("ecAFID" => "Employee", "ecCID" => "Credentialing", "ecDueDate" => "Due Date", "ecUploadedOn" => "Uploaded On",
        "ecFileName" => "File", "eoActive" => "Status");
    static $postOverrided = array();


    static function query($conditions = '', array $orderby = array(), $limit = 0)
    {
        $query = "SELECT *                           
                  FROM " . self::$dt["tbl"] . " left join credentialings on cID = ecCID ";
        $q = self::PrepareLoadQuery($query, $conditions, $orderby, $limit);

        $addons = array();

        return str_replace("*", (empty($addons) ? "*" : ("*,\n" . implode(",\n", $addons))), $q);
    }
	
	 public static function CheckEmployeeCredentialings($afID )
    {
       
		 $today  = val::currentDate(MYSQL_DATE_TIME);
		 
		 $q = "select * from employee_credentialing
			left join  credentialings   ON  cID  = ecCID
			where 
			(ecDueDate < '{$today}' and cType ='recurring' and ecUploadedOn IS NULL
			and cActive='Yes' and ecAFID = {$afID}
			)
			XOR
			( ecDueDate < '{$today}' and cType = 'one-time' and ecUploadedOn IS NULL
			and cActive='Yes' and ecAFID = {$afID}
			)";

		
		
		 $data = db::PrepareLoad($q);
		 
        
			 
        return ! empty($data);
		
		
    }
	
	 public static function LoadEmployeeCredentialings($afID, $cond = "", 
								$order = " ecUploadedOn ASC, ecDueDate DESC",$due='',$mode='completed')
    {
       if (! $cond =='') $cond = ' and '.$cond;
       if (! $due =='') $due .=' and ';
	   
	   if ($mode=='admin'){
			$q = "select * from employee_credentialing
				LEFT join  credentialings   ON  ecCID=cID  
				where 
				( ".$due." cType ='recurring' ".$cond." and cActive='Yes' and ecAFID = {$afID})
				XOR
				( cType = 'one-time' ".$cond."and cActive='Yes' and ecAFID = {$afID})
				";
				//echo $q;
		}
		
		if ($mode=='completed'){
			$q = "select * from employee_credentialing
				left join  credentialings   ON  cID  = ecCID
				where 
				( 
				  (
				   (".$due." cType ='recurring' ".$cond.") 
				   
				  )
				  AND
				  (cActive='Yes' and ecAFID = {$afID})
				)
				XOR
				(
				( cType = 'one-time' ".$cond." and cActive='Yes' and ecAFID = {$afID}  )
				)";
		}

//if ($mode=='completed') echo $q.'<hr>';
		
		if ($mode=='pending'){
			$q = "select * from employee_credentialing
				left join  credentialings   ON  cID  = ecCID
				WHERE 
				(
					(
						(ecIsApplicableForMe = 'yes' and  ecFileName IS NULL )
						
						AND (
							NOT (EXISTS( 
										SELECT * FROM  employee_credentialing  
										WHERE ecAFID = {$afID} AND ecCID = cID AND ecIsApplicableForMe='no'
									)
							)
						)
					)
					OR  
							( cType ='recurring' and cActive='Yes' and ecAFID = {$afID} and 
							  ecUploadedOn IS NULL and ecFileName IS NOT NULL ) 
				)
				AND
				
				( 	
						(".$due." cType ='recurring' ".$cond."  and cActive='Yes' and ecAFID = {$afID})
					OR 
						(cOldType = 'one-time' and cActive='Yes' and ecAFID = {$afID}
						and ecUploadedOn IS NOT NULL and cID = ecCID )
					
						
				)
				XOR
				(
					( cType = 'one-time' ".$cond."and cActive='Yes' and ecAFID = {$afID} )
				AND
					NOT ( 
						cOldType = 'recurring' and cActive='Yes' and ecAFID = {$afID}
					AND 
						EXISTS( 
							SELECT * FROM  employee_credentialing  
							WHERE ecAFID = {$afID} AND ecCID = cID AND ecUploadedOn IS NOT NULL 
						)
					)
				)";	
		}
		
/***********

XOR
	(
		( cType = 'one-time' ".$cond."and cActive='Yes' and ecAFID = {$afID} )
	AND
		NOT ( 
			cOldType = 'recurring' and cActive='Yes' and ecAFID = {$afID}
		AND 
			EXISTS( 
				SELECT * FROM  employee_credentialing  
				WHERE ecAFID = {$afID} AND ecCID = cID AND ecUploadedOn IS NOT NULL 
			)
		)
	)";		
***********/
//if ($mode=='pending') echo $q.'<br><br>';
   		 $data = db::PrepareLoad($q);

        if ($data === false) {
            $data = [];
        } else {
            foreach ($data as &$item) {
                $item["cName"] = htmlspecialchars($item["cName"]);
            }
        }
        //print ($q);
        $Processed = self::dropStalePendingCredentialings(SkipUloadedCredentials($data));

        if ($mode === 'admin') {
            $Processed = self::ensureCredentialingTypesVisible($afID, $Processed);
            $Processed = self::collapseCredentialingDisplayRows($Processed);
        }

        return ($Processed);

    }

    /**
     * If SkipUloadedCredentials dropped every row for a credentialing type, restore the best row from DB.
     */
    public static function ensureCredentialingTypesVisible($afID, array $rows)
    {
        $afID = (int) $afID;
        $present = [];
        foreach ($rows as $row) {
            $present[(int) $row['ecCID']] = true;
        }
        $q = 'SELECT DISTINCT ecCID FROM ' . self::$dt['tbl'] . ' WHERE ecAFID=' . $afID . ' AND ecActive="Yes"';
        $types = db::PrepareLoad($q);
        if ($types === false) {
            return $rows;
        }
        foreach ($types as $type) {
            $cID = (int) $type['ecCID'];
            if (isset($present[$cID])) {
                continue;
            }
            $best = self::loadBestCredentialingRowForDisplay($afID, $cID);
            if ($best !== false) {
                $best['cName'] = htmlspecialchars($best['cName']);
                $rows[] = $best;
                $present[$cID] = true;
            }
        }
        return $rows;
    }

    public static function loadBestCredentialingRowForDisplay($afID, $cID)
    {
        $afID = (int) $afID;
        $cID = (int) $cID;
        $q = 'SELECT ec.*, c.* FROM ' . self::$dt['tbl'] . ' ec
            LEFT JOIN credentialings c ON c.cID = ec.ecCID
            WHERE ec.ecAFID=' . $afID . ' AND ec.ecCID=' . $cID . ' AND ec.ecActive="Yes" AND c.cActive="Yes"
            ORDER BY (ec.ecUploadedOn IS NULL) ASC, ec.ecUploadedOn DESC, ec.ecDueDate ASC';
        $rows = db::PrepareLoad($q);
        if ($rows === false || empty($rows)) {
            return false;
        }
        if (self::credentialingHasActiveCoverage($afID, $cID)) {
            foreach ($rows as $row) {
                if (!empty($row['ecUploadedOn']) || !empty($row['ecFileName'])) {
                    return $row;
                }
            }
        }
        foreach ($rows as $row) {
            if (empty($row['ecUploadedOn']) && empty($row['ecFileName'])) {
                return $row;
            }
        }
        return $rows[0];
    }

    /** One row per credentialing type for admin/employee lists (latest upload, else nearest open item). */
    public static function collapseCredentialingDisplayRows(array $rows)
    {
        if (count($rows) < 2) {
            return $rows;
        }
        $byCredentialing = [];
        foreach ($rows as $row) {
            $byCredentialing[$row['ecCID']][] = $row;
        }
        $collapsed = [];
        foreach ($byCredentialing as $group) {
            $afID = (int) $group[0]['ecAFID'];
            $cID = (int) $group[0]['ecCID'];
            $withUpload = array_values(array_filter($group, static function ($r) {
                return !empty($r['ecUploadedOn']) || !empty($r['ecFileName']);
            }));
            if (!empty($withUpload) && self::credentialingHasActiveCoverage($afID, $cID)) {
                usort($withUpload, static function ($a, $b) {
                    return strtotime($b['ecUploadedOn'] ?? '1970-01-01') <=> strtotime($a['ecUploadedOn'] ?? '1970-01-01');
                });
                $collapsed[] = $withUpload[0];
                continue;
            }
            $open = array_values(array_filter($group, static function ($r) {
                return empty($r['ecUploadedOn']) && empty($r['ecFileName']);
            }));
            if (!empty($open)) {
                usort($open, static function ($a, $b) {
                    return strtotime($a['ecDueDate'] ?? '1970-01-01') <=> strtotime($b['ecDueDate'] ?? '1970-01-01');
                });
                $collapsed[] = $open[0];
                continue;
            }
            if (!empty($withUpload)) {
                usort($withUpload, static function ($a, $b) {
                    return strtotime($b['ecUploadedOn'] ?? '1970-01-01') <=> strtotime($a['ecUploadedOn'] ?? '1970-01-01');
                });
                $collapsed[] = $withUpload[0];
                continue;
            }
            $collapsed[] = $group[0];
        }
        return $collapsed;
    }

    /**
     * Latest expiration among active rows for this employee/credentialing type.
     */
    public static function getLatestExpirationDate($afID, $cID)
    {
        $afID = (int) $afID;
        $cID = (int) $cID;
        $q = 'SELECT MAX(ecExpiredDate) AS mx FROM ' . self::$dt['tbl'] .
            ' WHERE ecAFID=' . $afID . ' AND ecCID=' . $cID . ' AND ecActive="Yes" AND ecExpiredDate IS NOT NULL';
        $row = db::PrepareLoadSingleRow($q);
        if (empty($row['mx'])) {
            return null;
        }
        return $row['mx'];
    }

    /** Credentialing is still within its renewal/expiration window. */
    public static function credentialingHasActiveCoverage($afID, $cID)
    {
        $latest = self::getLatestExpirationDate($afID, $cID);
        if ($latest === null) {
            return false;
        }
        return strtotime($latest) >= time();
    }

    /**
     * Drop duplicate open rows that are overdue while a valid expiration still exists (cron duplicates).
     */
    public static function dropStalePendingCredentialings(array $rows)
    {
        if (empty($rows)) {
            return $rows;
        }
        $filtered = [];
        foreach ($rows as $row) {
            if (empty($row['ecUploadedOn']) && !empty($row['ecDueDate']) && strtotime($row['ecDueDate']) < time()) {
                if (self::credentialingHasActiveCoverage($row['ecAFID'], $row['ecCID'])) {
                    continue;
                }
            }
            $filtered[] = $row;
        }
        return $filtered;
    }


    public static function LoadEmployeeCredentialingsOLD($afID, $cond = "", $order = " ecUploadedOn ASC, ecDueDate DESC")
    {
        $afid = intval($afID);
        $q = "select *                  
              from `" . self::$dt['tbl'] . "`
              left join `credentialings` on `cID` = `ecCID` 
              where `ecAFID` = " . $afid;

        if (!empty($cond)) {
            $q .= " and " . $cond;
        }

        if (!empty($order)) {
            $q .= " order by " . $order;
        }

        if (!empty($cond)) {
            $cond = " and " . $cond;
        }
        $q =
'select * from (SELECT * FROM `employee_credentialing` LEFT JOIN `credentialings` on cID=ecCID WHERE ecAFID='.$afid.' and ecUploadedOn is null and DATE(ecDueDate) < CURRENT_DATE '.$cond.' order by ecDueDate ASC) as a
union all
select * from (SELECT * FROM `employee_credentialing` LEFT JOIN `credentialings` on cID=ecCID WHERE ecAFID='.$afid.' and ecUploadedOn is null and DATE(ecDueDate) >= CURRENT_DATE '.$cond.' order by ecDueDate ASC) as b
union all
select * from (SELECT * FROM `employee_credentialing` LEFT JOIN `credentialings` on cID=ecCID WHERE ecAFID='.$afid.' and ecUploadedOn is not null '.$cond.' order by ecUploadedOn DESC) as c';

        $data = db::PrepareLoad($q);
        if ($data === false) {
            $data = [];
        } else {
            foreach ($data as &$item) {
                $item["cName"] = htmlspecialchars($item["cName"]);
            }
        }
		 
        return $data;
		
		
    }

    public static function AssignEmployeeCredentialings($afID, $afHiredForPID, $startDate)
    {
        $q = "SELECT * FROM credentialings LEFT JOIN credentialing_positions ON cID=cpCID WHERE cActive='Yes' AND cpPID=" . $afHiredForPID;
		
        $tasks = db::PrepareLoad($q);
		
        if(is_array($tasks)) {
            foreach ($tasks as $task) {
                $task["ecExpiredDateObj"] = $startDate;
                self::AddRecord($afID, $task);
            }
        }
		
		
    }

    /**
     * Create missing position credentialing rows (employees added under Admin → Employees, not via Applications).
     */
    public static function syncCredentialingsForEmployee($afID)
    {
        $afID = (int) $afID;
        if ($afID < 1) {
            return;
        }
        $emp = db::PrepareLoadSingleRow(
            'SELECT afHiredForPID, afStartDate, afActive FROM apply_forms WHERE afID=' . $afID
        );
        if ($emp === false || ($emp['afActive'] ?? '') !== 'Hired') {
            return;
        }
        $pid = (int) $emp['afHiredForPID'];
        if ($pid < 1) {
            return;
        }
        $expected = (int) db::PrepareLoadSingleCellValue(
            'SELECT COUNT(DISTINCT c.cID) FROM credentialings c
             INNER JOIN credentialing_positions cp ON cp.cpCID = c.cID
             WHERE c.cActive=\'Yes\' AND cp.cpPID=' . $pid
        );
        if ($expected < 1) {
            return;
        }
        $have = (int) db::PrepareLoadSingleCellValue(
            'SELECT COUNT(DISTINCT ec.ecCID) FROM employee_credentialing ec
             INNER JOIN credentialings c ON c.cID = ec.ecCID AND c.cActive=\'Yes\'
             INNER JOIN credentialing_positions cp ON cp.cpCID = c.cID AND cp.cpPID=' . $pid . '
             WHERE ec.ecAFID=' . $afID . ' AND ec.ecActive=\'Yes\''
        );
        if ($have >= $expected) {
            return;
        }
        $startDate = DateTime::createFromFormat(MYSQL_DATE, $emp['afStartDate']);
        if ($startDate === false) {
            $startDate = DateTime::createFromFormat('Y-m-d', (string) $emp['afStartDate']);
        }
        if ($startDate === false) {
            $startDate = new DateTime();
        }
        self::AssignEmployeeCredentialings($afID, $pid, $startDate);
    }

    public static function SetCredentialRenewalDate($ecID, $newDate,$emptyFileName)
    {
        if (isset(AppModel::$usr["afID"]) && !empty(AppModel::$usr["afID"])) {
			  $q = "select * from employee_credentialing WHERE ecID={$ecID}";
			  $emp_cred =db::PrepareLoadSingleRow($q);
			  
			  $q = "select * from credentialings WHERE cID={$emp_cred['ecCID']}";
			  $data = db::PrepareLoadSingleRow($q);
			  
			  
			  $newDate_ms = DateTime::createFromFormat(USER_DATE, $newDate);
            $timeframe = $data["cTimeFrameNum"].' '.$data["cTimeFrameDim"];
            
		  
            if($newDate_ms) {
					$today = new DateTime();
					
					$newDueDate_ms = DateTime::createFromFormat(USER_DATE, $newDate);
					$newDueDate_ms->add(date_interval_create_from_date_string($timeframe));
					
				
					
                if ($newDate_ms->format(MYSQL_DATE_TIME)  > $today->format(MYSQL_DATE_TIME)) {
                    if ($emptyFileName=='yes'){
							$q = 'update employee_credentialing set 
									ecExpiredDate="%s", ecDueDate="%s",ecFileName=NULL 
									where ecID=%d and ecAFID=%d';
									
							$q = sprintf($q,
								$newDate_ms->format(MYSQL_DATE_TIME) 
							   ,$newDueDate_ms->format(MYSQL_DATE_TIME)
								//$today->format(MYSQL_DATE_TIME)
							   ,$ecID
							   ,AppModel::$usr["afID"]);
						}
						else {
						   $q = 'update employee_credentialing set 
						   ecExpiredDate="%s", ecDueDate="%s" 
						   where ecID=%d and ecAFID=%d';
						   
						   $q = sprintf($q,
						  $newDate_ms->format(MYSQL_DATE_TIME) 
						   ,$newDueDate_ms->format(MYSQL_DATE_TIME) 
						   , $ecID
						   ,AppModel::$usr["afID"]);
						}
					   
					   db::SQL($q);
					   
					   msg::put("Date was changed.", "success");
                } else {
                    msg::put("Expiration/renewal can not be in the past.", "error");
                }
            } else {
                msg::put($newDate . " is not a valid date. Please enter date in \"m/d/y\" format.", "error");
            }
        }
    }
	

    public static function SaveCredentialingFile()
    {
        $target_dir = CREDENTIALING_UPLOAD_DIR;
        $fileName = basename($_FILES[CREDENTIALING_FIELD_NAME]["name"]);
        $error = $_FILES[CREDENTIALING_FIELD_NAME]["error"];
		
        if (($error > 0) || (empty($_FILES[CREDENTIALING_FIELD_NAME]["tmp_name"]))) {
            msg::set("Sorry, there was an error uploading your file.", "error");
            return false;
        }

        if ($_FILES[CREDENTIALING_FIELD_NAME]["size"] > CREDENTIALING_MAX_FILE_SIZE) {
            msg::set("File too big. Maximum allowed is ".round(CREDENTIALING_MAX_FILE_SIZE / 1048576)."Mb.", "error");
            $error = 1;
        }

        $fileType = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (!in_array($fileType, explode(',', CREDENTIALING_EXT_ALLOWED))) {
            msg::set("Sorry, only PDF, DOC, DOCX, XLS, XLSX, JPG, PNG files are allowed." . $fileType, "error");
            $error = 1;
        }

        if ($error === 0) {
            $ecID = filter_input(INPUT_POST, "ecID", FILTER_SANITIZE_NUMBER_INT);
            $data = EmployeeCredentialingModel::dataById($ecID);

            if ($data) {

                if ($data["ecAFID"] != AppModel::$usr["afID"]) {
                    msg::set("Sorry, there was an error uploading your file.", "error");
                    return false;
                }

                if ($data["cType"] === "recurring") {
                    val::init("server");
                    if (val::required("credentialingExpDate", "") && val::validDate("credentialingExpDate")) {
                        $data["ecExpiredDateObj"] = DateTime::createFromFormat(USER_DATE, cf::requestStr(INPUT_POST, "credentialingExpDate"));
                        if ($data["ecExpiredDateObj"]) {
                            $now = new DateTime();
                            if($data["ecExpiredDateObj"] < $now) {
                                msg::set("Expiration/renewal can not be in the past.", "error");
                                return false;
                            } else {
                            }
                        } else {
                            msg::set("Sorry, there was an error uploading your file.", "error");
                            return false;
                        }
                    } else {
						
						    if ($data['cHasExpirationDate'] !='no'){
								msg::set("Sorry, there was an error uploading your file.", "error");
								return false;
							}
                    }
                }
                
                //ini_set('error_reporting', E_ALL);
                //ini_set('display_errors', '1');
                
                $targetFileName = CREDENTIALING_FILE_NAME . $data["ecID"];
                if (move_uploaded_file($_FILES[CREDENTIALING_FIELD_NAME]["tmp_name"], $target_dir . $targetFileName)) {
                    $qFormat = 'update ' . self::$dt["tbl"] . ' set ecFileName="%s", ecUploadedOn=CURRENT_TIMESTAMP where ecID=%d';
                    $q = sprintf($qFormat, $fileName, $data["ecID"]);
                    db::SQL($q);

                    if($data["cType"] === 'recurring') {
                        self::AddRecord($data["ecAFID"], $data, true);
                    }

                    msg::set('File uploaded successfully!', 'success');
                    
                        // call Credentialing Backup update script i.e.
                        // copy credentialing TO BACKUP folder and BACKUP DB table
                    //$_SESSION['key'] = ""; // WRITE THE KEY HERE
                    //include($_SERVER["DOCUMENT_ROOT"] . "/employee-credentialing-backup/update.php");
                    
                    
                } else {
                    msg::set("Sorry, there was an error uploading your file.", "error");
                    return false;
                }
            }
        }

        return true;
    }

    public static function AddRecord($afID, $data, $skipCheck = false) {
	
		if ($data['cHasExpirationDate'] =='no') {
			$date = new DateTime();
			cf::addTimeFrameToDate($date, $data['cRenewalTimeFrameNum'], $data['cRenewalTimeFrameDim']);
			$data["ecExpiredDate"] = $date->format(MYSQL_DATE_TIME); 
			$expDate = strtotime($data["ecExpiredDate"], time());
			$timeframe = $expDate;
		} else {
			if(isset($data["ecExpiredDateObj"]) && (!empty($data["ecExpiredDateObj"]))) {
				$data["ecExpiredDate"] = $data["ecExpiredDateObj"]->format(MYSQL_DATE_TIME);//GLOBAL_PHP_DATETIME);
				$expDate = strtotime($data["ecExpiredDate"], time());
				  
				$timeframe = $expDate;
			}
			else {
				$data["ecExpiredDate"] = null;
				$timeframe = time();
			}
		}	
		
        switch ($data["cTimeFrameDim"]) {
            case 'day(s)':
                $timeframe = strtotime("+{$data["cTimeFrameNum"]} days", $timeframe);
                break;
            case 'week(s)':
                $timeframe = strtotime("+{$data["cTimeFrameNum"]} weeks", $timeframe);
                break;
            case 'month(s)':
                $timeframe = strtotime("+{$data["cTimeFrameNum"]} months", $timeframe);
                break;
            case 'year(s)':
                $timeframe = strtotime("+{$data["cTimeFrameNum"]} years", $timeframe);
                break;
        }

        $insert = true;
        if(!$skipCheck) {
            if(($data["cKeepFiles"] == "Yes")) {
                $qmodel = 'select ecID from employee_credentialing where ecAFID=%d and ecCID=%d and ecUploadedOn is null';
                $q = sprintf($qmodel, $afID, $data["cID"]);
                $old = db::PrepareLoadSingleRow($q);
                if(!empty($old)) {
                   $qmodel = 
					  'update employee_credentialing set ecDueDate = "%s" where ecAFID=%d and ecCID=%d and ecUploadedOn is null';
               
					  $q = sprintf($qmodel, date("Y-m-d H:i:s", $timeframe), $afID, $data["cID"]);
                    db::SQL($q);
                    $insert = false;
                } else {
                    $qmodel = 'select ecID from employee_credentialing where ecAFID=%d and ecCID=%d and ecUploadedOn is not null';
                    $q = sprintf($qmodel, $afID, $data["cID"]);
                    $old = db::PrepareLoadSingleRow($q);
                    if(!empty($old)) {
                        if($data["cType"] !== "recurring") {
                            $insert = false;
                        }
                    }
                }
            } else {
                $qmodel = 'delete from '.self::$dt["tbl"].' where ecAFID=%d and ecCID=%d and ecUploadedOn is null';
                $q = sprintf($qmodel, $afID, $data["cID"]);
                db::SQL($q);
            }
        }

        if($insert) {
		
          $qmodel = 'insert into employee_credentialing 
		   (ecAFID, ecCID,ecNotApplicForMe,ecDueDate, ecActive, ecAdded, ecExpiredDate, ecUploadedOn)
   		   values (%d, %d, "%s","%s", "Yes", "%s", "%s",NULL)';
            
			
			if ($data['cType'] == 'one-time'){
				$data["cExpiredDate"] = val::currentDate(MYSQL_DATE);
				$DueDate = DateTime::createFromFormat(MYSQL_DATE, $data["cExpiredDate"]);
				cf::addTimeFrameToDate($DueDate, $data["cTimeFrameNum"], $data["cTimeFrameDim"]);
				$data["cDueDate"] = $DueDate->format(MYSQL_DATE_TIME);
			}
			
			if ($data['cType'] == 'recurring'){
				if (! isset($data['ecAFID']) || self::firstTimeInsert($data['ecAFID'],$data['ecCID'])){
					$data["cExpiredDate"] = val::currentDate(MYSQL_DATE);
					$DueDate = DateTime::createFromFormat(MYSQL_DATE, $data["cExpiredDate"]);
					cf::addTimeFrameToDate($DueDate, $data["cTimeFrameNum"], $data["cTimeFrameDim"]);
					$data["cDueDate"] = $DueDate->format(MYSQL_DATE_TIME);
				}
				else {
					$data["cExpiredDate"] = $data["ecDueDate"];
					$DueDate = DateTime::createFromFormat(MYSQL_DATE_TIME, $data["cExpiredDate"]);
					cf::addTimeFrameToDate($DueDate, $data['cRenewalTimeFrameNum'], $data['cRenewalTimeFrameDim']);
					$data["cDueDate"] = $DueDate->format(MYSQL_DATE_TIME);
				}
			}
			
			if ($data['cHasExpirationDate'] == 'yes' && isset($_POST['credentialingExpDate'])){
				$date=DateTime::createFromFormat(USER_DATE,$_POST['credentialingExpDate']);
				$data["cExpiredDate"]=$date->format(MYSQL_DATE_TIME);
				cf::addTimeFrameToDate($date, $data['cRenewalTimeFrameNum'], $data['cRenewalTimeFrameDim']);
				$data["cDueDate"]=$data["cExpiredDate"];
			}
			
			if ($data['cHasExpirationDate'] == 'no' && isset($data['ecAFID'])){
				//Auto-set Expiration Date to: Today + Renewal Time Frame
				$today = new DateTime();
				cf::addTimeFrameToDate($today, $data['cRenewalTimeFrameNum'], $data['cRenewalTimeFrameDim']);
				$data["cExpiredDate"]=$today->format(MYSQL_DATE_TIME);
				$data["cDueDate"]=$data["cExpiredDate"];
				
				if ($data['cImportantWhenDocCompleated'] == 'no'){
					// nothing to do
				}
				if ($data['cImportantWhenDocCompleated'] == 'yes'){
					// Auto-set Expiration Date to: (Document Completion Date) + (Renewal Time Frame)
					$Date = DateTime::createFromFormat(USER_DATE, cf::requestStr(INPUT_POST, 'credentialingComplDate'));
					cf::addTimeFrameToDate($Date, $data['cRenewalTimeFrameNum'], $data['cRenewalTimeFrameDim']);
					$data["cDueDate"] = $Date->format(MYSQL_DATE_TIME);
					$data["cExpiredDate"]= $data["cDueDate"];
					//echo '>>>>'.$data["cExpiredDate"].' '.$data["cDueDate"];exit;
				}
				
			}
			
			/********
			insert into employee_credentialing 
		   (ecAFID, ecCID,ecNotApplicForMe,ecDueDate, ecActive, ecAdded, ecExpiredDate, ecUploadedOn)
   		   values (%d, %d, "%s","%s", "Yes", "%s", "%s",NULL)';
			******/
			$q = sprintf($qmodel, 
			   $afID, 
			   $data["cID"],
			   $data['cNotApplForSomeEmployees'],
			   $data['cDueDate'], 
			   val::currentDate(MYSQL_DATE_TIME),
			   $data["cExpiredDate"]	 
			   );
		
             db::SQL($q);
        }
    }
	
	 public static function  firstTimeInsert($empID,$credID){
		 $q = "SELECT * FROM employee_credentialing
		 WHERE ecAFID={$empID} AND ecCID={$credID} AND ecUploadedOn IS NOT NULL";
		 $res = db::PrepareLoad($q);
		 return empty($res);		 
	 }

    public static function RemoveRecord($ecID)
    {
        $q = 'delete from `' . self::$dt["tbl"] . '` where `' . self::$dt["key"] . '`=' . intval($ecID);
        db::SQL($q);
    }
	
	public static function RemoveNotApplicForMe($ecID) {
		$q="SELECT * FROM employee_credentialing WHERE ecID=".$ecID;
		$res = db::PrepareLoadSingleRow($q);
		if (is_null($res['ecFileName'])) $add=',ecUploadedOn = NULL ';
		else $add='';
		
		$q="UPDATE employee_credentialing SET ecIsApplicableForMe = 'yes' {$add} WHERE ecID=".$ecID;
		db::SQL($q);
		return true;
	}

    public static function RemoveFile($data) {
        $filename = CREDENTIALING_UPLOAD_DIR . CREDENTIALING_FILE_NAME . $data["ecID"];
        if(file_exists($filename)) {
            unlink($filename);
        }

        $eData = EmployeeModel::dataById($data["ecAFID"]);
        $cData = CredentialingModel::dataById($data["ecCID"]);

        if(!in_array($eData["afHiredForPID"], $cData["cPositions"])) {
            self::RemoveRecord($data["ecID"]);
            return true;
        }

        if($data["cType"] === "recurring") {
            $q = 'select max(ecID) maxID from '.self::$dt["tbl"] . ' where ecAFID = '.$data['ecAFID'].' and ecCID='.$data['ecCID'].' and ecUploadedOn is not null';
            $maxID = db::PrepareLoadSingleCellValue($q);
            if($maxID > $data["ecID"]) {
                self::RemoveRecord($data["ecID"]);
            } else {
                $q = 'delete from '.self::$dt["tbl"] . ' where ecAFID = '.$data['ecAFID'].' and ecCID='.$data['ecCID'].' and ecUploadedOn is null';
                db::SQL($q);
                $q = 'update '.self::$dt["tbl"] . ' set ecUploadedOn = null, ecFileName = null where ecID = '.$data["ecID"];
                db::SQL($q);
            }
            return true;
        } else {
            $q = 'update '.self::$dt["tbl"] . ' set ecUploadedOn = null, ecFileName = null where ecID = '.$data["ecID"];
            db::SQL($q);
            return true;
        }

        return false;
    }

    public static function RemovePosition($cID, $pID) {

        $q = 'delete from '.self::$dt["tbl"]. ' 
              where ecUploadedOn is null and ecCID = '.$cID.' and exists(select afID from apply_forms where afID = ecAFID and afHiredForPID='.$pID.')';
        db::SQL($q);
    }

    public static function AddPosition($cID, $pID) {
        $cData = CredentialingModel::dataById($cID);
        $empls = EmployeeModel::getActiveEmployeesHiredFor($pID);

        foreach ($empls as $empl) {
            self::AddRecord($empl["afID"], $cData);
        }

    }

    public static function AddPositionIfNotExists($cID, $pID) {
        $cData = CredentialingModel::dataById($cID);
        $empls = EmployeeModel::getActiveEmployeesHiredFor($pID);

        foreach ($empls as $empl) {
            $qmodel = 'select count(ecID) cnt from employee_credentialing where ecAFID=%d and ecCID=%d';

            if($cData["cType"] === "recurring") {
                $qmodel .= ' and ecUploadedOn is null ';
            }

            $q = sprintf($qmodel, $empl["afID"], $cID);

            $cnt = db::PrepareLoadSingleCellValue($q);
            if($cnt == 0) {
                self::AddRecord($empl["afID"], $cData, true);
            }
        }
    }

    public static function RemoveCredentialings($cID) {
        $q = 'delete from '.self::$dt["tbl"].' where ecUploadedOn is null and ecCID='.$cID;
        db::SQL($q);
    }

    public static function AddCredentialings($cData) {
        $positions = implode(',', $cData["cPositions"]);
        $empls = EmployeeModel::getActiveEmployeesHiredFor($positions);

        foreach ($empls as $empl) {
            $afID = $empl["afID"];
            if($cData["cType"] === "recurring") {
                self::AddRecord($afID, $cData);
            } else {
                $qmodel = 'select ecID from employee_credentialing where ecAFID=%d and ecCID=%d';
                $q = sprintf($qmodel, $afID, $cData["cID"]);
                $old = db::PrepareLoadSingleRow($q);
                if(empty($old)) {
                    self::AddRecord($afID, $cData);
                }
            }
        }
    }

    public static function ChangeEmployeePosition($afID, $newPosition) {
        $creds = array_column(CredentialingPositionsModel::LoadPositionCredentialings($newPosition), "cpCID");
        if(!empty($creds)) {
            $qmodel = 'delete from '.self::$dt["tbl"].' where ecAFID=%d and ecCID not in ('.implode(',', $creds).') and ecUploadedOn is null';
            $q = sprintf($qmodel, $afID);
            db::SQL($q);
        } else {
            $qmodel = 'delete from '.self::$dt["tbl"].' where ecAFID=%d and ecUploadedOn is null';
            $q = sprintf($qmodel, $afID);
            db::SQL($q);
        }
        self::AssignEmployeeCredentialings($afID, $newPosition, new DateTime());
    }

    public static function ChangeCredentialingTimeFrame($cID, $oldTFNum, $oldTFDim, $newTFNum, $newTFDim) {
        if (isset($cID)){
		 $q = 'select * from employee_credentialing where ecCID='.$cID;
        $tasks = self::PrepareLoad($q);
		} else $tasks=array();

        if(is_array($tasks)) {
            $zeroTime = new DateTime();
            $oTF = EmployeeOnboardingModel::ConvertTimeFrameToTimestamp($oldTFNum, $oldTFDim, $zeroTime);
            $nTF = EmployeeOnboardingModel::ConvertTimeFrameToTimestamp($newTFNum, $newTFDim, $zeroTime);
            $tfDiv = $nTF - $oTF;

            foreach ($tasks as $task) {
                $oldDate = strtotime($task["ecDueDate"]);
                $newDate = $oldDate + $tfDiv;
                $q = 'update employee_credentialing set ecDueDate="'.date('Y-m-d H:i:s', $newDate).'" where ecID='.$task["ecID"];
                db::SQL($q);
            }
        }
    }

}
