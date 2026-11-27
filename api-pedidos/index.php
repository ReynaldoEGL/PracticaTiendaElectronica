<?php
require __DIR__.'/common.php';
function service(string $name,string $path,string $method='GET',?array $data=null): array {
 $ports=['productos'=>8002,'envios'=>8003,'inventario'=>8004,'carrito'=>8005,'pagos'=>8007];
 $ch=curl_init('http://api-'.$name.':'.$ports[$name].$path);
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Internal-Key: '.getenv('INTERNAL_KEY')]]);
 if($data!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($data));
 $raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
 if($raw===false||$status>=500||$status===0)fail(503,'Servicio '.$name.' no disponible. Reintenta.');
 $res=json_decode($raw,true);if(!is_array($res))fail(503,'Respuesta inválida de '.$name);
 if($status>=400)fail($status,$res['error']??'Operación rechazada por '.$name);
 return $res;
}
function present(array $row): array { $row['id']=(int)$row['id'];$row['usuario_id']=(int)$row['usuario_id'];$row['items']=json_decode($row['items'],true);foreach(['subtotal','costo_envio','total'] as $k){$row[$k]=(int)$row[$k.'_centavos']/100;unset($row[$k.'_centavos']);}if(isset($row['creado']))$row['creado']=(new DateTimeImmutable($row['creado']))->format(DATE_ATOM);unset($row['clave'],$row['checkout_iniciado']);return $row; }
function getOrder(PDO $db,int $id,bool $lock=false): array { $row=one($db,'SELECT * FROM pedidos WHERE id=?'.($lock?' FOR UPDATE':''),[$id]);if(!$row)fail(404,'Pedido no encontrado');return $row; }
route(function($m,$p){
 $db=pg();
 $db->exec("CREATE TABLE IF NOT EXISTS pedidos(id BIGSERIAL PRIMARY KEY,usuario_id BIGINT NOT NULL,clave VARCHAR(80) NOT NULL,items JSONB NOT NULL,direccion TEXT NOT NULL,codigo_postal VARCHAR(5) NOT NULL,subtotal_centavos BIGINT NOT NULL,costo_envio_centavos BIGINT NOT NULL,total_centavos BIGINT NOT NULL,metodo_pago VARCHAR(30) NOT NULL,estado VARCHAR(20) NOT NULL DEFAULT 'pendiente',guia VARCHAR(50),checkout_iniciado BOOLEAN NOT NULL DEFAULT FALSE,creado TIMESTAMPTZ NOT NULL DEFAULT now(),UNIQUE(usuario_id,clave))");
 $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS un_pedido_pendiente ON pedidos(usuario_id) WHERE estado='pendiente'");
 if($p==='/health'&&$m==='GET')out(['status'=>'ok']);
 if($p==='/api/pedidos'&&$m==='POST'){
  $u=auth();$uid=(int)$u['sub'];$b=body();if(isset($b['usuario_id'])&&$b['usuario_id']!==$uid)fail(403,'Acceso denegado');
  $key=strvalida($b['idempotency_key']??bin2hex(random_bytes(16)),80);
  if($old=one($db,'SELECT * FROM pedidos WHERE usuario_id=? AND clave=?',[$uid,$key]))out(present($old));
  if(one($db,"SELECT id FROM pedidos WHERE usuario_id=? AND estado='pendiente'",[$uid]))fail(409,'Ya tienes un pedido pendiente. Continúa desde Mis pedidos.');
  $dir=strvalida($b['direccion']??null,300);$cp=strvalida($b['codigo_postal']??null,5);if(!preg_match('/^\d{5}$/D',$cp))fail(400,'Código postal inválido');$metodo=$b['metodo_pago']??'tarjeta';if(!in_array($metodo,['tarjeta','transferencia','rechazado'],true))fail(400,'Método inválido');
  $cart=service('carrito','/api/carrito/'.$uid);$items=[];$sub=0;$qty=0;
  foreach($cart['items'] as $i){$pid=(int)$i['producto_id'];$cant=(int)$i['cantidad'];$prod=service('productos','/api/productos/'.$pid);$c=(int)round($prod['precio']*100);$sub+=$c*$cant;$qty+=$cant;$items[]=['producto_id'=>$pid,'cantidad'=>$cant,'nombre'=>$prod['nombre'],'precio'=>$c/100];}
  if(!$items||count($items)>100||$qty>1000)fail(400,'Carrito vacío o excede el límite');
  $quote=service('envios','/api/envios/cotizar','POST',['codigo_postal'=>$cp,'cantidad'=>$qty]);$ship=(int)round($quote['costo_envio']*100);
  $row=one($db,"INSERT INTO pedidos(usuario_id,clave,items,direccion,codigo_postal,subtotal_centavos,costo_envio_centavos,total_centavos,metodo_pago) VALUES (?,?,CAST(? AS jsonb),?,?,?,?,?,?) ON CONFLICT DO NOTHING RETURNING *",[$uid,$key,json_encode($items),$dir,$cp,$sub,$ship,$sub+$ship,$metodo]);
  if(!$row){$row=one($db,'SELECT * FROM pedidos WHERE usuario_id=? AND clave=?',[$uid,$key]);if(!$row)fail(409,'Ya tienes un pedido pendiente');out(present($row));}
  out(present($row),201);
 }
 if($m==='GET'&&preg_match('~^/api/pedidos/usuario/(\d+)$~',$p,$a)){owner((int)$a[1]);out(array_map('present',run($db,'SELECT * FROM pedidos WHERE usuario_id=? ORDER BY id DESC',[$a[1]])->fetchAll()));}
 if($m==='POST'&&preg_match('~^/api/pedidos/(\d+)/checkout$~',$p,$a)){
  $id=(int)$a[1];$row=getOrder($db,$id);owner((int)$row['usuario_id']);
  // Persist the attempt before any remote effects; cancellation is blocked thereafter.
  run($db,"UPDATE pedidos SET checkout_iniciado=TRUE WHERE id=? AND estado='pendiente'",[$id]);
  $db->beginTransaction();
  try {
   $row=getOrder($db,$id,true);if($row['estado']!=='pendiente'){$db->commit();out(present($row));}
   $items=array_map(fn($i)=>['producto_id'=>(int)$i['producto_id'],'cantidad'=>(int)$i['cantidad']],json_decode($row['items'],true));
   try { service('inventario','/api/inventario/reservar','POST',['pedido_id'=>$id,'items'=>$items]); }
   catch(ApiError $e){if($e->status===409&&$e->getMessage()==='Inventario insuficiente'){$row=one($db,"UPDATE pedidos SET estado='cancelado' WHERE id=? RETURNING *",[$id]);$db->commit();out(present($row));}throw $e;}
   $payment=service('pagos','/api/pagos/procesar','POST',['pedido_id'=>$id,'usuario_id'=>(int)$row['usuario_id'],'monto'=>(int)$row['total_centavos']/100,'metodo_pago'=>$row['metodo_pago']]);
   if($payment['estado']==='rechazado'){
    service('inventario','/api/inventario/liberar','POST',['pedido_id'=>$id]);
    $row=one($db,"UPDATE pedidos SET estado='cancelado' WHERE id=? RETURNING *",[$id]);
   }else{
    service('inventario','/api/inventario/confirmar','POST',['pedido_id'=>$id]);
    $guide=service('envios','/api/envios/generar','POST',['pedido_id'=>$id]);
    service('carrito','/api/carrito/'.$row['usuario_id'].'/vaciar','DELETE',['pedido_id'=>$id,'items'=>$items]);
    $row=one($db,"UPDATE pedidos SET estado='pagado',guia=? WHERE id=? RETURNING *",[$guide['guia'],$id]);
   }
   $db->commit();out(present($row));
  } catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
 }
 if($m==='PATCH'&&preg_match('~^/api/pedidos/(\d+)/estado$~',$p,$a)){
  admin();$id=(int)$a[1];$b=body();$target=$b['estado']??'';
  if($target==='enviado')$row=one($db,"UPDATE pedidos SET estado='enviado' WHERE id=? AND estado='pagado' RETURNING *",[$id]);
  elseif($target==='cancelado')$row=one($db,"UPDATE pedidos SET estado='cancelado' WHERE id=? AND estado='pendiente' AND NOT checkout_iniciado RETURNING *",[$id]);
  else fail(400,'Transición no permitida');if(!$row){getOrder($db,$id);fail(409,'Transición no permitida');}out(present($row));
 }
});
