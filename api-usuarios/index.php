<?php
require __DIR__.'/common.php';
route(function($m,$p){
 $db=dbsqlite('usuarios.sqlite');
 $db->exec("CREATE TABLE IF NOT EXISTS usuarios (id INTEGER PRIMARY KEY AUTOINCREMENT,nombre TEXT NOT NULL,correo TEXT UNIQUE NOT NULL,hash TEXT NOT NULL,rol TEXT NOT NULL DEFAULT 'cliente')");
 if(!one($db,'SELECT id FROM usuarios WHERE correo=?',['admin@tienda.test'])) run($db,'INSERT OR IGNORE INTO usuarios(nombre,correo,hash,rol) VALUES (?,?,?,?)',['Administrador','admin@tienda.test',password_hash(getenv('ADMIN_PASSWORD'),PASSWORD_DEFAULT),'admin']);
 if($p==='/health'&&$m==='GET') out(['status'=>'ok']);
 if($p==='/api/usuarios/registro'&&$m==='POST'){
  $b=body();$nombre=strvalida($b['nombre']??null,100);$correo=strtolower(strvalida($b['correo']??null));$pass=$b['contrasena']??null;
  if(!filter_var($correo,FILTER_VALIDATE_EMAIL)||!is_string($pass)||strlen($pass)<8||strlen($pass)>72) fail(400,'Correo o contraseña inválidos (8 a 72 caracteres)');
  if(one($db,'SELECT id FROM usuarios WHERE correo=?',[$correo])) fail(409,'Correo ya registrado');
  run($db,'INSERT INTO usuarios(nombre,correo,hash) VALUES (?,?,?)',[$nombre,$correo,password_hash($pass,PASSWORD_DEFAULT)]);
  out(['id'=>(int)$db->lastInsertId(),'nombre'=>$nombre,'correo'=>$correo,'rol'=>'cliente'],201);
 }
 if($p==='/api/usuarios/login'&&$m==='POST'){
  $b=body();$correo=strtolower(strvalida($b['correo']??null));$pass=$b['contrasena']??'';$u=one($db,'SELECT * FROM usuarios WHERE correo=?',[$correo]);
  if(!$u||!is_string($pass)||!password_verify($pass,$u['hash'])) fail(401,'Credenciales incorrectas');
  $t=token($u);unset($u['hash']);out(['token'=>$t,'usuario'=>$u]);
 }
 if($m==='GET'&&preg_match('~^/api/usuarios/(\d+)$~',$p,$a)){owner((int)$a[1]);$u=one($db,'SELECT id,nombre,correo,rol FROM usuarios WHERE id=?',[$a[1]]);if(!$u)fail(404,'Usuario no encontrado');out($u);}
});
