# Nexo Tienda — Arquitectura de Microservicios Multi-Stack

Plataforma de comercio electrónico construida como un conjunto de **8 microservicios independientes** (cada uno con su propio lenguaje, base de datos y contenedor) más un **frontend en Angular**, todo orquestado con **Docker Compose** dentro de la red interna `red-tienda`.

> Proyecto académico. Demuestra cómo servicios desacoplados se comunican para formar una aplicación distribuida. No es una implementación de producción (ver [Alcance y limitaciones](#12-alcance-y-limitaciones)).

---

## Índice

1. [Arquitectura](#1-arquitectura)
2. [Microservicios](#2-microservicios)
3. [Estructura del repositorio](#3-estructura-del-repositorio)
4. [Requisitos](#4-requisitos)
5. [Puesta en marcha desde cero](#5-puesta-en-marcha-desde-cero)
6. [Uso de la aplicación](#6-uso-de-la-aplicación)
7. [Contratos de API](#7-contratos-de-api)
8. [Flujo de compra (checkout)](#8-flujo-de-compra-checkout)
9. [Seguridad y autenticación](#9-seguridad-y-autenticación)
10. [Pruebas de integración](#10-pruebas-de-integración)
11. [Comandos útiles de Docker](#11-comandos-útiles-de-docker)
12. [Alcance y limitaciones](#12-alcance-y-limitaciones)
13. [Conceptos técnicos demostrados](#13-conceptos-técnicos-demostrados)
14. [Solución de problemas](#14-solución-de-problemas)

---

## 1. Arquitectura

```
                      Navegador  →  http://localhost:4200
                           │
                  ┌────────▼─────────┐
                  │ frontend-tienda  │  Angular compilado + Nginx
                  │ (proxy inverso)  │  /api/<servicio>/* → servicio
                  └────────┬─────────┘
        ┌──────────┬───────┼────────┬───────────┬──────────┬─────────┐
        ▼          ▼       ▼        ▼           ▼          ▼         ▼
   api-usuarios api-productos api-envios api-inventario api-carrito api-pedidos api-pagos api-resenas
     :8001        :8002       :8003      :8004          :8005      :8006      :8007     :8008
     PHP          PHP         Python     Go             Node.js    PHP        Java      Python
     SQLite       SQLite      SQLite     JSON           JSON       PostgreSQL PostgreSQL MongoDB

   api-pedidos (orquestador) ──HTTP interno──▶ carrito, productos, envios, inventario, pagos
   api-carrito ───────────────HTTP interno──▶ productos, inventario
   api-resenas ───────────────HTTP interno──▶ productos
```

- Todos los contenedores comparten la red Docker **`red-tienda`** y se encuentran por nombre (`http://api-productos:8002`): *service discovery* de Docker.
- El navegador solo habla con Nginx (mismo origen, sin CORS). Nginx reenvía cada prefijo `/api/<dominio>` al servicio correspondiente y **elimina** cualquier cabecera `X-Internal-Key` que venga del exterior.
- Cada servicio administra **su propio almacenamiento** (*database per service*) en un volumen independiente.

## 2. Microservicios

| # | Servicio | Tecnología | Almacenamiento | Puerto | Responsabilidad |
|---|----------|-----------|----------------|--------|-----------------|
| 1 | `api-usuarios` | PHP 8.3 | SQLite (volumen) | 8001 | Registro, login (JWT), perfil y roles |
| 2 | `api-productos` | PHP 8.3 | SQLite (volumen) | 8002 | Catálogo, categorías, precios |
| 3 | `api-envios` | Python 3.12 + FastAPI | SQLite (volumen) | 8003 | Cotización, generación de guía y rastreo |
| 4 | `api-inventario` | Go 1.23 + Gin | JSON (volumen) | 8004 | Existencias, reservas, confirmación y liberación |
| 5 | `api-carrito` | Node.js 22 + Express | JSON (volumen) | 8005 | Carrito por usuario |
| 6 | `api-pedidos` | PHP 8.3 | **PostgreSQL 16** (`db-pedidos`) | 8006 | Órdenes, historial, estados y orquestación del checkout |
| 7 | `api-pagos` | Java 21 + Spring Boot 3.4 | **PostgreSQL 16** (`db-pagos`) | 8007 | Pasarela simulada y comprobantes |
| 8 | `api-resenas` | Python 3.12 + FastAPI | **MongoDB 7** (`db-resenas`) | 8008 | Calificaciones (1–5) y comentarios |
| 9 | `frontend-tienda` | Angular 19 + Nginx | — | 4200 | Interfaz única que consume las 8 APIs |

Todos los puertos se publican solo en `127.0.0.1` (no son accesibles desde otras máquinas). Cada servicio expone `GET /health`.

## 3. Estructura del repositorio

Monorepo:

```
tienda-microservicios/
├── docker-compose.yml        # Orquesta 8 APIs + 3 bases de datos + frontend
├── .env.example              # Plantilla de variables (copiar a .env)
├── README.md
├── pruebas/
│   └── integracion.ps1       # Prueba de extremo a extremo (PowerShell)
├── api-usuarios/             # PHP + Dockerfile
├── api-productos/            # PHP + Dockerfile
├── api-envios/               # Python (FastAPI) + Dockerfile
├── api-inventario/           # Go (Gin) + Dockerfile
├── api-carrito/              # Node.js (Express) + Dockerfile
├── api-pedidos/              # PHP + PostgreSQL + Dockerfile
├── api-pagos/                # Java (Spring Boot) + PostgreSQL + Dockerfile
├── api-resenas/              # Python (FastAPI) + MongoDB + Dockerfile
└── frontend-tienda/          # Angular + Nginx + Dockerfile
```

Cada carpeta tiene su propio `Dockerfile`, por lo que cualquier servicio puede construirse y desplegarse de forma aislada.

## 4. Requisitos

- **Docker** con Docker Compose v2 (Docker Desktop en Windows/macOS, o Docker Engine + plugin `compose` en Linux).
- Conexión a internet en la primera construcción (descarga imágenes base y dependencias de Maven, Go, npm y pip).
- ~3 GB libres de disco y ~4 GB de RAM recomendados.
- *Opcional:* PowerShell 7 (`pwsh`) para ejecutar `pruebas/integracion.ps1` fuera de Windows.

No necesitas instalar PHP, Java, Go, Node ni Python: todo se compila dentro de los contenedores.

## 5. Puesta en marcha desde cero

### 5.1 Crear el archivo `.env`

El `docker-compose.yml` exige cuatro secretos y no arranca si faltan. Se crean a partir de `.env.example`.

**Linux / macOS (bash o zsh):**

```bash
cat > .env <<EOF
JWT_SECRET=$(openssl rand -hex 32)
INTERNAL_KEY=$(openssl rand -hex 32)
POSTGRES_PASSWORD=$(openssl rand -hex 24)
MONGO_PASSWORD=$(openssl rand -hex 24)
ADMIN_PASSWORD=AdminDemo2026!
EOF
```

**Windows (PowerShell):**

```powershell
function Secreto($n) { -join ((1..$n) | ForEach-Object { '{0:x}' -f (Get-Random -Maximum 16) }) }
@"
JWT_SECRET=$(Secreto 64)
INTERNAL_KEY=$(Secreto 64)
POSTGRES_PASSWORD=$(Secreto 48)
MONGO_PASSWORD=$(Secreto 48)
ADMIN_PASSWORD=AdminDemo2026!
"@ | Set-Content -Encoding ascii .env
```

*(Si tu entrega incluye el script `preparar.ps1`, ejecutarlo genera este mismo archivo:
`powershell -NoProfile -ExecutionPolicy Bypass -File .\preparar.ps1`.)*

| Variable | Uso |
|----------|-----|
| `JWT_SECRET` | Firma y validación de los tokens JWT (compartido por todos los servicios) |
| `INTERNAL_KEY` | Clave para llamadas **entre microservicios** (cabecera `X-Internal-Key`) |
| `POSTGRES_PASSWORD` | Contraseña del usuario `tienda` en `db-pedidos` y `db-pagos` |
| `MONGO_PASSWORD` | Contraseña del usuario `tienda` en `db-resenas` |
| `ADMIN_PASSWORD` | Contraseña de `admin@tienda.test` (se crea al primer arranque) |

> Usa solo caracteres alfanuméricos en las contraseñas de Postgres y Mongo, porque se insertan en una URI.
> El archivo `.env` está en `.gitignore`: **no lo subas al repositorio**.

### 5.2 Validar, construir y levantar

```bash
docker compose config --quiet                          # valida el compose y el .env
docker compose up -d --build --wait --wait-timeout 300 # construye y espera a que todo esté "healthy"
docker compose ps                                      # estado de los contenedores
```

La primera construcción tarda varios minutos (Maven, Go y Angular). Cuando termine, los 8 servicios y las 3 bases de datos deben aparecer como `healthy`.

### 5.3 Abrir la aplicación

http://localhost:4200

### 5.4 Detener

```bash
docker compose stop        # detiene (conserva contenedores y datos)
docker compose down        # elimina contenedores, conserva volúmenes (datos)
docker compose down -v     # elimina contenedores Y datos persistentes
```

> ⚠️ No uses `down -v` si quieres conservar usuarios, pedidos, pagos y reseñas.

## 6. Uso de la aplicación

**Cuentas:**
- Administrador: `admin@tienda.test` / el valor de `ADMIN_PASSWORD`.
- Cliente: crea una cuenta desde *Iniciar sesión → Crear una cuenta* (contraseña de 8 a 72 caracteres).

**Datos iniciales:** se siembran 6 productos con su inventario.

| ID | Producto | Categoría | Precio (MXN) | Stock inicial |
|----|----------|-----------|--------------|---------------|
| 1 | Audífonos inalámbricos | Audio | 699.00 | 20 |
| 2 | Teclado mecánico | Computación | 899.00 | 15 |
| 3 | Mouse inalámbrico | Computación | 349.00 | 30 |
| 4 | Bocina portátil | Audio | 549.00 | 12 |
| 5 | Mochila para laptop | Accesorios | 499.00 | 10 |
| 6 | Base para laptop | Accesorios | 379.00 | 18 |

**Vistas del frontend:**

1. **Catálogo:** cuadrícula con buscador, filtro por categoría y calificación promedio.
2. **Detalle de producto:** información completa, existencias (botón *Actualizar existencias*) y reseñas con formulario.
3. **Carrito y checkout:** resumen, cotizador de envío por código postal, dirección, método de pago simulado y confirmación.
4. **Mis pedidos:** historial con estado, comprobante de pago, número de guía y rastreo.
5. *(Apoyo)* Login/registro y perfil.

**Métodos de pago simulados:** `tarjeta` y `transferencia` (siempre aprobados) y `rechazado` (siempre rechazado, para probar la compensación). No se solicitan datos bancarios reales.

**Tarifas de envío:** CP que empieza con `36`, `37`, `38` o `76` → local: **$65 + $12 por cada unidad adicional**, 2 días. Cualquier otro → **$110 + $12 por unidad adicional**, 5 días.

## 7. Contratos de API

Todas las APIs responden JSON y usan códigos HTTP estándar (200, 201, 400, 401, 403, 404, 409, 500, 503). Los errores tienen la forma `{"error": "mensaje"}`. Desde el navegador todo se accede por `http://localhost:4200/api/...`; también puedes llamar directamente a cada puerto.

Leyenda de acceso: 🌐 público · 🔑 JWT del usuario · 👤 JWT del propietario del recurso · 🛡️ JWT de administrador · ⚙️ solo llamada interna entre servicios.

### 7.1 api-usuarios (8001)

| Método | Ruta | Acceso | Descripción |
|--------|------|--------|-------------|
| POST | `/api/usuarios/registro` | 🌐 | Registra usuario `{nombre, correo, contrasena}` → 201 (409 si el correo existe) |
| POST | `/api/usuarios/login` | 🌐 | `{correo, contrasena}` → `{token, usuario}` (401 si son incorrectas) |
| GET | `/api/usuarios/{id}` | 👤 | Perfil del usuario |

### 7.2 api-productos (8002)

| Método | Ruta | Acceso | Descripción |
|--------|------|--------|-------------|
| GET | `/api/productos` | 🌐 | Lista el catálogo |
| GET | `/api/productos/{id}` | 🌐 | Detalle (404 si no existe) |
| POST | `/api/productos` | 🛡️ | Crea `{nombre, descripcion, precio, categoria, imagen_url}` |

### 7.3 api-envios (8003)

| Método | Ruta | Acceso | Descripción |
|--------|------|--------|-------------|
| POST | `/api/envios/cotizar` | 🌐 | `{codigo_postal, cantidad}` → `{costo_envio, dias_estimados}` |
| POST | `/api/envios/generar` | ⚙️ | `{pedido_id}` → guía `MX-XXXXXXXXXXXXXXXX` (estado `preparando`) |
| GET | `/api/envios/rastreo/{guia}` | 🌐 | Estado: `preparando`, `en_transito` o `entregado` |
| PATCH | `/api/envios/rastreo/{guia}` | 🛡️ | *(extra)* Actualiza el estado del paquete |

### 7.4 api-inventario (8004)

| Método | Ruta | Acceso | Descripción |
|--------|------|--------|-------------|
| GET | `/api/inventario/{producto_id}` | 🌐 | Unidades disponibles |
| POST | `/api/inventario/reservar` | ⚙️ | Descuenta unidades `{pedido_id, items[]}` (409 `Inventario insuficiente`) |
| POST | `/api/inventario/confirmar` | ⚙️ | *(extra)* Confirma la reserva tras el pago |
| POST | `/api/inventario/liberar` | ⚙️ | *(extra)* Devuelve el stock (compensación) |
| POST | `/api/inventario/reabastecer` | 🛡️ | Incrementa `{producto_id, cantidad}` |

### 7.5 api-carrito (8005)

| Método | Ruta | Acceso | Descripción |
|--------|------|--------|-------------|
| GET | `/api/carrito/{usuario_id}` | 👤 | Artículos del carrito |
| POST | `/api/carrito/{usuario_id}/agregar` | 👤 | `{producto_id, cantidad}`; valida producto y existencias (409 si excede el stock) |
| DELETE | `/api/carrito/{usuario_id}/producto/{producto_id}` | 👤 | *(extra)* Quita un producto |
| DELETE | `/api/carrito/{usuario_id}/vaciar` | 👤 / ⚙️ | Vacía el carrito |

### 7.6 api-pedidos (8006)

| Método | Ruta | Acceso | Descripción |
|--------|------|--------|-------------|
| POST | `/api/pedidos` | 🔑 | Crea un pedido `pendiente` a partir del carrito: `{direccion, codigo_postal, metodo_pago, idempotency_key}`. El servidor calcula subtotal (precios reales del catálogo) y envío |
| GET | `/api/pedidos/usuario/{usuario_id}` | 👤 | Historial del cliente |
| POST | `/api/pedidos/{id}/checkout` | 👤 | *(extra)* Ejecuta reserva, pago, guía y cierre del pedido |
| PATCH | `/api/pedidos/{id}/estado` | 🛡️ | `pagado → enviado` o `pendiente → cancelado` (si no se inició el checkout) |

Estados: `pendiente`, `pagado`, `enviado`, `cancelado`. Solo se permite un pedido `pendiente` por usuario.

### 7.7 api-pagos (8007)

| Método | Ruta | Acceso | Descripción |
|--------|------|--------|-------------|
| POST | `/api/pagos/procesar` | ⚙️ | `{pedido_id, usuario_id, monto, metodo_pago}` → registra la transacción (`aprobado` / `rechazado`) y genera recibo `REC-…` |
| GET | `/api/pagos/pedido/{pedido_id}` | 👤 | Comprobante de pago del pedido |

### 7.8 api-resenas (8008)

| Método | Ruta | Acceso | Descripción |
|--------|------|--------|-------------|
| GET | `/api/resenas/producto/{producto_id}` | 🌐 | `{resenas[], promedio}` |
| POST | `/api/resenas` | 🔑 | `{producto_id, usuario_id, calificacion (1-5), comentario}`; una reseña por usuario y producto (409 si repite) |

### Ejemplo rápido con curl

```bash
# Registro e inicio de sesión
curl -s -X POST localhost:4200/api/usuarios/registro -H 'Content-Type: application/json' \
  -d '{"nombre":"Ana","correo":"ana@example.test","contrasena":"Clave12345"}'
TOKEN=$(curl -s -X POST localhost:4200/api/usuarios/login -H 'Content-Type: application/json' \
  -d '{"correo":"ana@example.test","contrasena":"Clave12345"}' | python3 -c 'import sys,json;print(json.load(sys.stdin)["token"])')

# Agregar al carrito (el usuario nuevo suele tener id 2; el admin es el 1)
curl -s -X POST localhost:4200/api/carrito/2/agregar -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' -d '{"producto_id":1,"cantidad":2}'
```

## 8. Flujo de compra (checkout)

1. El usuario inicia sesión (`api-usuarios`) y obtiene un JWT.
2. Consulta el catálogo (`api-productos`), la disponibilidad (`api-inventario`) y las reseñas (`api-resenas`).
3. Agrega artículos al carrito (`api-carrito`, que valida producto y stock).
4. Cotiza el envío (`api-envios`) y crea el pedido (`api-pedidos`), que lee el carrito, consulta los precios reales y recotiza el envío.
5. Al confirmar, `POST /api/pedidos/{id}/checkout` orquesta:

```
 reservar inventario ──(sin stock)──▶ pedido cancelado
        │
 procesar pago ──(rechazado)──▶ liberar inventario → pedido cancelado (carrito se conserva)
        │
   (aprobado)
        ▼
 confirmar inventario → generar guía → vaciar carrito → pedido "pagado" con guía
```

Cuando el pago se aprueba: se descuenta el inventario, se vacía el carrito, el pedido pasa a `pagado` y se genera la guía de rastreo (estado inicial `preparando`).

**Idempotencia (evita cobros y descuentos duplicados):**
- `api-pedidos`: `idempotency_key` único por usuario; repetir la petición devuelve el mismo pedido.
- `api-inventario`: reserva identificada por `pedido_id`; repetirla no vuelve a descontar.
- `api-pagos`: `pedido_id` es llave primaria; un reintento devuelve el pago ya registrado.
- `api-envios`: una sola guía por pedido.
- `api-carrito`: el vaciado por pedido se registra para no repetirse.

**Compensación:** si el pago es rechazado, el stock reservado se libera y el pedido se cancela sin guía.

## 9. Seguridad y autenticación

- **JWT (HS256)** emitido por `api-usuarios` (vigencia de 2 horas, claims `sub` y `rol`). Cada servicio lo valida de forma independiente con el `JWT_SECRET` compartido: *autenticación distribuida*, sin consultar al servicio de usuarios.
- **Roles:** `cliente` y `admin`. Los recursos de un usuario solo son accesibles por su propietario (403 en caso contrario).
- **Llamadas internas:** las operaciones sensibles (reservar stock, procesar pagos, generar guías) exigen `X-Internal-Key`; Nginx la elimina de las peticiones externas, por lo que un cliente no puede invocarlas.
- Contraseñas con `password_hash` (bcrypt); validación de entradas en todos los servicios; precios y totales calculados siempre en el servidor.
- Puertos publicados únicamente en `127.0.0.1`.

## 10. Pruebas de integración

Con el sistema levantado:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\pruebas\integracion.ps1
```

En Linux/macOS: `pwsh ./pruebas/integracion.ps1`.

El script verifica los `/health` de los 8 servicios y recorre el caso completo: registro (y duplicados), login, perfil propio/ajeno, permisos de administrador, carrito, cotización, creación idempotente del pedido, pago aprobado con guía, descuento exacto de stock, carrito vaciado, comprobante, rastreo, reintento sin duplicados, reseñas (y duplicadas), pago rechazado con liberación de stock, e historial. Termina con *“Todas las comprobaciones de integración pasaron.”*

> La prueba necesita al menos 3 unidades del producto 1 en inventario. Si se agotó, reabastece como administrador (`POST /api/inventario/reabastecer`) o reinicia con `docker compose down -v`.

## 11. Comandos útiles de Docker

| Comando | Función |
|---------|---------|
| `docker compose up -d` | Levantar los servicios |
| `docker compose up -d --build` | Reconstruir y levantar |
| `docker compose ps` | Consultar el estado |
| `docker compose logs` | Consultar registros |
| `docker compose logs -f` | Registros en tiempo real (`Ctrl+C` sale sin detener nada) |
| `docker compose logs --tail 100 api-pedidos` | Últimos registros de un servicio |
| `docker compose stop` / `start` | Detener / iniciar contenedores |
| `docker compose down` | Eliminar contenedores conservando los volúmenes |
| `docker compose down -v` | Eliminar contenedores **y datos** |

**Si modificas código**, no necesitas reconstruir todo:

```bash
docker compose up -d --build api-inventario     # solo el servicio modificado
docker compose up -d --build frontend-tienda    # cambios en Angular
```

**Desarrollo del frontend con recarga en vivo:** levanta los backends con Docker y, dentro de `frontend-tienda/`, ejecuta `npm install && npm start`. El `proxy.conf.json` redirige `/api/*` a los puertos 8001–8008 de `localhost`.

## 12. Alcance y limitaciones

La práctica usa una **orquestación síncrona de las compras, con compensaciones y reintentos**. No constituye una transacción ACID distribuida ni una implementación de producción. Tampoco incluye un proceso automático de reconciliación de pedidos interrumpidos ni soporta múltiples réplicas de los servicios que almacenan archivos JSON (`api-inventario` y `api-carrito`) ni de los que usan SQLite. Estas simplificaciones son intencionales para mantener un alcance académico razonable.

Otras consideraciones: los servicios PHP usan el servidor integrado de PHP (`php -S`), adecuado para desarrollo y demostración; la pasarela de pagos es una simulación; el stock mostrado en el detalle se actualiza al abrirlo o con el botón de actualizar.

## 13. Conceptos técnicos demostrados

| Concepto | Aplicación en el proyecto |
|----------|---------------------------|
| Desacoplamiento | Cada servicio tiene código y contenedor propios |
| Responsabilidad única | Cada API administra un dominio específico |
| Arquitectura multi-stack | PHP, Python, Go, Node.js, Java y Angular |
| Comunicación síncrona | Solicitudes HTTP entre microservicios |
| API REST | Endpoints, métodos HTTP y respuestas JSON |
| Database per service | Cada servicio administra su propio almacenamiento |
| Contenerización | Dockerfiles independientes |
| Orquestación | Docker Compose |
| Service discovery | Resolución de nombres mediante la red de Docker |
| Proxy inverso | Nginx |
| Autenticación distribuida | JWT |
| Idempotencia | Prevención de pagos y descuentos duplicados |
| Compensación | Liberación de inventario ante pagos rechazados |
| Persistencia | Volúmenes independientes |

## 14. Solución de problemas

| Problema | Solución |
|----------|----------|
| `Docker daemon no disponible` | Abre Docker Desktop / inicia el servicio `docker` |
| `required variable ... is missing` | Falta crear o completar el `.env` (sección 5.1) |
| `port is already allocated` | Otra aplicación usa el puerto; identifícala y ciérrala (`ss -ltnp`, `netstat -ano`) |
| `dependency failed to start` | Revisa los logs del servicio que falló |
| HTTP 401 | Inicia sesión nuevamente (el token dura 2 horas) |
| HTTP 403 | El usuario no tiene permisos sobre ese recurso |
| HTTP 409 | Duplicados, existencias insuficientes o ya hay un pedido pendiente |
| HTTP 503 | Un servicio relacionado no está disponible; revisa `docker compose ps` |
| Angular no refleja cambios | `docker compose up -d --build frontend-tienda` |
| Contraseña incorrecta de PostgreSQL / Mongo | Cambiaste el `.env` después de crear los volúmenes: `docker compose down -v` y vuelve a levantar |

Para revisar errores de un servicio:

```bash
docker compose logs --tail 100 api-pedidos
docker compose logs --tail 100 api-pagos
docker compose logs --tail 100 frontend-tienda
```