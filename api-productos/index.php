<?php
require __DIR__.'/common.php';
function product($a){$a['precio']=(int)$a['precio_centavos']/100;unset($a['precio_centavos']);return $a;}
route(function($m,$p){
 $db=dbsqlite('productos.sqlite');$db->exec('CREATE TABLE IF NOT EXISTS productos(id INTEGER PRIMARY KEY AUTOINCREMENT,nombre TEXT NOT NULL,descripcion TEXT NOT NULL,precio_centavos INTEGER NOT NULL,categoria TEXT NOT NULL,imagen_url TEXT NOT NULL)');
 $seed=[['Audífonos inalámbricos','Audio Bluetooth con estuche de carga',69900,'Audio'],['Teclado mecánico','Teclado compacto con iluminación',89900,'Computación'],['Mouse inalámbrico','Mouse ergonómico de 1600 DPI',34900,'Computación'],['Bocina portátil','Bocina Bluetooth recargable',54900,'Audio'],['Mochila para laptop','Compartimento acolchado de 15 pulgadas',49900,'Accesorios'],['Base para laptop','Soporte ajustable de aluminio',37900,'Accesorios']];
 foreach($seed as $i=>$x)run($db,'INSERT OR IGNORE INTO productos(id,nombre,descripcion,precio_centavos,categoria,imagen_url) VALUES (?,?,?,?,?,?)',[$i+1,...$x,'']);
 if($p==='/health'&&$m==='GET')out(['status'=>'ok']);
 if($p==='/api/productos'&&$m==='GET')out(array_map('product',run($db,'SELECT * FROM productos ORDER BY id')->fetchAll()));
 if($p==='/api/productos'&&$m==='POST'){admin();$b=body();$url=$b['imagen_url']??'';if(!is_string($url)||strlen($url)>500||($url!==''&&!preg_match('~^https?://~i',$url)))fail(400,'URL inválida');run($db,'INSERT INTO productos(nombre,descripcion,precio_centavos,categoria,imagen_url) VALUES (?,?,?,?,?)',[strvalida($b['nombre']??null),strvalida($b['descripcion']??null,1000),cents($b['precio']??null),strvalida($b['categoria']??null),$url]);out(product(one($db,'SELECT * FROM productos WHERE id=?',[$db->lastInsertId()])),201);}
 if($m==='GET'&&preg_match('~^/api/productos/(\d+)$~',$p,$a)){$v=one($db,'SELECT * FROM productos WHERE id=?',[$a[1]]);if(!$v)fail(404,'Producto no encontrado');out(product($v));}
});
