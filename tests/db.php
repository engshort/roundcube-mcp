<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !isset($app)) exit(1);
final class FixtureDB extends rcube_db {
    private $proc, $pipes, $changed;
    function __construct(){
        $this->proc=proc_open(['python3',__DIR__.'/sqlite.py'],[0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$this->pipes);
    }
    function __destruct(){
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) fclose($pipe);
        }
        if (is_resource($this->proc) && proc_close($this->proc)!==0) {
            fwrite(STDERR,"Fixture database worker failed\n");
            exit(1);
        }
    }
    function table_name($table,$quoted=false){return $table;}
    function query($query,...$params){
        fwrite($this->pipes[0],json_encode([$query,$params])."\n");
        [$this->changed,$rows]=json_decode((string) fgets($this->pipes[1]),true,512,JSON_THROW_ON_ERROR);
        return $rows;
    }
    function startTransaction(){ $this->query('BEGIN');return true; }
    function endTransaction(){ $this->query('COMMIT');return true; }
    function rollbackTransaction(){ $this->query('ROLLBACK');return true; }
    function fetch_assoc($result=null){return $result[0]??false;}
    function affected_rows($result=null){return $this->changed;}
    function is_error($result=null){return false;}
    function quote($input,$type=null){return "'".str_replace("'","''",$input)."'";}
}
