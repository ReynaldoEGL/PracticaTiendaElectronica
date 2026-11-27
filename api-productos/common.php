<?php
class ApiError extends Exception { public function __construct(public int $status, string $message) { parent::__construct($message); } }
function fail(int $status,string $msg): never { throw new ApiError($status,$msg); }
function out($data,int $status=200): never { http_response_code($status); header('Content-Type: application/json; charset=utf-8'); echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function body(): array { $data=json_decode(file_get_contents('php://input'),true); if(!is_array($data)) fail(400,'JSON inválido'); return $data; }
function strvalida($x,int $max=200): string { if(!is_string($x)||trim($x)===''||strlen($x)>$max) fail(400,'Texto inválido'); return trim($x); }
function entero($x,int $min=1,int $max=1000000): int { if(!is_int($x)||$x<$min||$x>$max) fail(400,'Número inválido'); return $x; }
function cents($x): int { if(!is_int($x)&&!is_float($x)) fail(400,'Precio inválido'); if($x<=0||$x>1000000||abs($x*100-round($x*100))>0.00001) fail(400,'Precio inválido'); return (int)round($x*100); }
function enc(string $v): string { return rtrim(strtr(base64_encode($v),'+/','-_'),'='); }
function dec(string $v): string|false { return base64_decode(strtr($v,'-_','+/'),true); }
function token(array $u): string { $a=enc(json_encode(['alg'=>'HS256','typ'=>'JWT'])); $b=enc(json_encode(['sub'=>(string)$u['id'],'rol'=>$u['rol'],'exp'=>time()+7200])); return "$a.$b.".enc(hash_hmac('sha256',"$a.$b",getenv('JWT_SECRET'),true)); }
function auth(): array { $h=$_SERVER['HTTP_AUTHORIZATION']??''; if(!preg_match('/^Bearer (\S+)$/',$h,$m)) fail(401,'Inicia sesión'); $p=explode('.',$m[1]); if(count($p)!==3) fail(401,'Token inválido'); [$a,$b,$sig]=$p; $head=json_decode(dec($a)?:'',true); $v=json_decode(dec($b)?:'',true); if(($head['alg']??'')!=='HS256'||!hash_equals(enc(hash_hmac('sha256',"$a.$b",getenv('JWT_SECRET'),true)),$sig)||!is_array($v)||!isset($v['sub'],$v['exp'])||!ctype_digit((string)$v['sub'])||$v['exp']<=time()) fail(401,'Token inválido o vencido'); return $v; }
function owner(int $id): array { $u=auth(); if((int)$u['sub']!==$id) fail(403,'Acceso denegado'); return $u; }
function admin(): void { if((auth()['rol']??'')!=='admin') fail(403,'Acceso denegado'); }
function internal(): bool { $s=getenv('INTERNAL_KEY'); return $s!==false&&$s!==''&&hash_equals($s,$_SERVER['HTTP_X_INTERNAL_KEY']??''); }
function dbsqlite(string $name): PDO { $db=new PDO('sqlite:/data/'.$name); $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000'); return $db; }
function pg(): PDO { return new PDO('pgsql:host='.getenv('DB_HOST').';dbname='.getenv('DB_NAME'),getenv('DB_USER'),getenv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); }
function one(PDO $db,string $sql,array $args=[]): array|false { $q=$db->prepare($sql);$q->execute($args);return $q->fetch(); }
function run(PDO $db,string $sql,array $args=[]): PDOStatement { $q=$db->prepare($sql);$q->execute($args);return $q; }
function route(callable $f): never { try { $f($_SERVER['REQUEST_METHOD'],parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)); fail(404,'Ruta no encontrada'); } catch(ApiError $e){out(['error'=>$e->getMessage()],$e->status);} catch(Throwable $e){error_log((string)$e);out(['error'=>'Error interno del servicio'],500);} }
