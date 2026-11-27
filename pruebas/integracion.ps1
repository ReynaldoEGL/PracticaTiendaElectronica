$ErrorActionPreference = 'Stop'
$base = 'http://localhost:4200/api'
function Api($method, $path, $body=$null, $token='') {
    $args = @{ Method=$method; Uri="$base/$path"; TimeoutSec=120; ErrorAction='Stop' }
    if ($token) { $args.Headers = @{Authorization="Bearer $token"} }
    if ($null -ne $body) {
        $args.ContentType='application/json; charset=utf-8'
        $args.Body=[Text.Encoding]::UTF8.GetBytes(($body | ConvertTo-Json -Depth 10 -Compress))
    }
    Invoke-RestMethod @args
}
function Assert($condition, $message) {
    if (-not $condition) { throw "FALLO: $message" }
    Write-Host "OK: $message" -ForegroundColor Green
}
function Expect-Status($status, [scriptblock]$operation, $message) {
    try { & $operation | Out-Null } catch {
        if ($_.Exception.Response -and [int]$_.Exception.Response.StatusCode -eq $status) {
            Write-Host "OK: $message" -ForegroundColor Green; return
        }
        throw
    }
    throw "FALLO: se esperaba HTTP $status - $message"
}
foreach ($port in 8001..8008) {
    $health=Invoke-RestMethod "http://localhost:$port/health" -TimeoutSec 10
    Assert ($health.status -eq 'ok') "Health $port"
}
$suffix=[Guid]::NewGuid().ToString('N').Substring(0,12)
$correo="prueba-$suffix@example.test"
$pass='Prueba2026!'
$user=Api POST 'usuarios/registro' @{nombre='Prueba integracion';correo=$correo;contrasena=$pass}
Assert ($user.id -gt 0) 'Registro de cliente'
Expect-Status 409 {Api POST 'usuarios/registro' @{nombre='Duplicado';correo=$correo;contrasena=$pass}} 'Correo duplicado'
Expect-Status 401 {Api POST 'usuarios/login' @{correo=$correo;contrasena='incorrecta'}} 'Credenciales incorrectas'
$login=Api POST 'usuarios/login' @{correo=$correo;contrasena=$pass}
$t=$login.token; $uid=$login.usuario.id
Assert ($t -and $uid -eq $user.id) 'Login JWT'
$profile=Api GET "usuarios/$uid" $null $t
Assert ($profile.correo -eq $correo) 'Perfil autorizado'
Expect-Status 403 {Api GET 'usuarios/1' $null $t} 'Perfil ajeno bloqueado'
Expect-Status 401 {Api GET "carrito/$uid"} 'Carrito requiere JWT'
$products=@(Api GET 'productos')
Assert ($products.Count -ge 6) 'Catalogo disponible'
$product=Api GET 'productos/1'
Assert ($product.id -eq 1) 'Detalle de producto'
Expect-Status 403 {Api POST 'productos' @{nombre='No autorizado'} $t} 'Creacion reservada al administrador'
$stock0=(Api GET 'inventario/1').disponibles
if ($stock0 -lt 3) { throw 'Se necesitan al menos 3 unidades del producto 1. Reabastece como admin o reinicia los datos de prueba.' }
Expect-Status 403 {Api POST 'inventario/reservar' @{pedido_id=999999;items=@(@{producto_id=1;cantidad=1})} $t} 'Reserva interna protegida'
$cart=Api POST "carrito/$uid/agregar" @{producto_id=1;cantidad=2} $t
Assert ($cart.items[0].cantidad -eq 2) 'Agregar dos productos al carrito'
$quote=Api POST 'envios/cotizar' @{codigo_postal='38000';cantidad=2}
Assert ($quote.costo_envio -eq 77 -and $quote.dias_estimados -eq 2) 'Cotizacion de envio'
$key=[Guid]::NewGuid().ToString('N')
$payload=@{usuario_id=$uid;direccion='Calle de prueba 123';codigo_postal='38000';metodo_pago='tarjeta';idempotency_key=$key}
$order=Api POST 'pedidos' $payload $t
Assert ($order.estado -eq 'pendiente' -and $order.total -eq (2*$product.precio+77)) 'Pedido consolidado por el backend'
$same=Api POST 'pedidos' $payload $t
Assert ($same.id -eq $order.id) 'Creacion idempotente'
$paid=Api POST "pedidos/$($order.id)/checkout" @{} $t
Assert ($paid.estado -eq 'pagado' -and $paid.guia) 'Pago aprobado y guia generada'
$stock1=(Api GET 'inventario/1').disponibles
Assert ($stock1 -eq ($stock0-2)) 'Stock disminuyo exactamente dos unidades'
$after=Api GET "carrito/$uid" $null $t
Assert (@($after.items).Count -eq 0) 'Carrito vacio'
$receipt=Api GET "pagos/pedido/$($order.id)" $null $t
Assert ($receipt.estado -eq 'aprobado' -and $receipt.monto -eq $order.total) 'Comprobante en PostgreSQL'
$track=Api GET "envios/rastreo/$($paid.guia)"
Assert ($track.estado -eq 'preparando') 'Rastreo'
$repeat=Api POST "pedidos/$($order.id)/checkout" @{} $t
Assert ($repeat.guia -eq $paid.guia -and (Api GET 'inventario/1').disponibles -eq $stock1) 'Reintento no duplica el descuento ni la guia'
$review=Api POST 'resenas' @{usuario_id=$uid;producto_id=1;calificacion=5;comentario='Prueba de integracion'} $t
Assert ($review.calificacion -eq 5) 'Resena guardada'
$reviews=Api GET 'resenas/producto/1'
Assert (@($reviews.resenas | Where-Object {$_.usuario_id -eq $uid}).Count -eq 1) 'Resena recuperada de MongoDB'
Expect-Status 409 {Api POST 'resenas' @{usuario_id=$uid;producto_id=1;calificacion=5;comentario='Duplicada'} $t} 'Resena duplicada bloqueada'
Api POST "carrito/$uid/agregar" @{producto_id=1;cantidad=1} $t | Out-Null
$decline=Api POST 'pedidos' @{usuario_id=$uid;direccion='Calle de prueba 123';codigo_postal='38000';metodo_pago='rechazado';idempotency_key=[Guid]::NewGuid().ToString('N')} $t
$cancelled=Api POST "pedidos/$($decline.id)/checkout" @{} $t
Assert ($cancelled.estado -eq 'cancelado' -and -not $cancelled.guia) 'Pago rechazado cancela pedido sin guia'
Assert ((Api GET 'inventario/1').disponibles -eq $stock1) 'Reserva liberada despues del rechazo'
Assert ((Api GET "carrito/$uid" $null $t).items[0].cantidad -eq 1) 'Carrito conservado tras rechazo'
$rejectedPayment=Api GET "pagos/pedido/$($decline.id)" $null $t
Assert ($rejectedPayment.estado -eq 'rechazado') 'Pago rechazado registrado'
$again=Api POST "pedidos/$($decline.id)/checkout" @{} $t
Assert ($again.estado -eq 'cancelado' -and (Api GET 'inventario/1').disponibles -eq $stock1) 'Reintento del rechazo no cambia stock'
$history=@(Api GET "pedidos/usuario/$uid" $null $t)
Assert (@($history | Where-Object {$_.id -eq $paid.id -or $_.id -eq $decline.id}).Count -eq 2) 'Historial de pedidos'
Api DELETE "carrito/$uid/vaciar" $null $t | Out-Null
Assert (@((Api GET "carrito/$uid" $null $t).items).Count -eq 0) 'Vaciado manual'
Write-Host 'Todas las comprobaciones de integracion pasaron.' -ForegroundColor Green
