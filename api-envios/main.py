import os, hmac, jwt
from fastapi import FastAPI, HTTPException, Header, Request
from fastapi.exceptions import RequestValidationError
from fastapi.responses import JSONResponse
app = FastAPI()
@app.exception_handler(RequestValidationError)
async def invalid(request: Request, exc: RequestValidationError):
    return JSONResponse(status_code=400, content={"error": "Datos inválidos"})
@app.exception_handler(HTTPException)
async def error(request: Request, exc: HTTPException):
    return JSONResponse(status_code=exc.status_code, content={"error": exc.detail})
def auth(authorization: str | None):
    try:
        if not authorization or not authorization.startswith("Bearer "):
            raise ValueError()
        return jwt.decode(authorization[7:], os.environ["JWT_SECRET"], algorithms=["HS256"], options={"require":["exp","sub"]})
    except (jwt.InvalidTokenError, ValueError):
        raise HTTPException(401, "Inicia sesión")
def interno(key: str | None):
    if not hmac.compare_digest(key or "", os.environ["INTERNAL_KEY"]):
        raise HTTPException(403, "Acceso denegado")

import sqlite3, uuid
from contextlib import closing
from pydantic import BaseModel, Field
from typing import Annotated
DB = "/data/envios.sqlite"
def conectar():
    conn = sqlite3.connect(DB, timeout=10)
    conn.row_factory = sqlite3.Row
    return conn
with closing(conectar()) as conn, conn:
    conn.execute("CREATE TABLE IF NOT EXISTS guias (pedido_id INTEGER PRIMARY KEY, guia TEXT UNIQUE, estado TEXT)")
class Cotizacion(BaseModel):
    codigo_postal: str = Field(pattern=r"^[0-9]{5}$")
    cantidad: int = Field(ge=1, le=1000, strict=True)
class Guia(BaseModel):
    pedido_id: int = Field(gt=0, strict=True)
@app.get("/health")
def health():
    with closing(conectar()) as conn: conn.execute("SELECT 1")
    return {"status":"ok"}
@app.post("/api/envios/cotizar")
def cotizar(data: Cotizacion):
    local = data.codigo_postal.startswith(("36", "37", "38", "76"))
    return {"costo_envio": (65 if local else 110) + 12 * (data.cantidad - 1), "dias_estimados": 2 if local else 5}
@app.post("/api/envios/generar", status_code=201)
def generar(data: Guia, x_internal_key: Annotated[str | None, Header()] = None):
    interno(x_internal_key)
    with closing(conectar()) as conn, conn:
        conn.execute("INSERT OR IGNORE INTO guias VALUES (?, ?, 'preparando')", (data.pedido_id, "MX-" + uuid.uuid4().hex[:16].upper()))
        return dict(conn.execute("SELECT * FROM guias WHERE pedido_id=?", (data.pedido_id,)).fetchone())
@app.get("/api/envios/rastreo/{guia}")
def rastrear(guia: str):
    with closing(conectar()) as conn:
        row = conn.execute("SELECT guia, estado FROM guias WHERE guia=?", (guia,)).fetchone()
        if row is None: raise HTTPException(404, "Guía no encontrada")
        return dict(row)
class Estado(BaseModel):
    estado: str = Field(pattern=r"^(preparando|en_transito|entregado)$")
@app.patch("/api/envios/rastreo/{guia}")
def estado(guia: str, data: Estado, authorization: Annotated[str | None, Header()] = None):
    if auth(authorization).get("rol") != "admin": raise HTTPException(403,"Acceso denegado")
    with closing(conectar()) as conn, conn:
        if not conn.execute("UPDATE guias SET estado=? WHERE guia=?", (data.estado, guia)).rowcount: raise HTTPException(404,"Guía no encontrada")
    return {"guia":guia,"estado":data.estado}
