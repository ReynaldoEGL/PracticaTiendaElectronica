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

from pymongo import MongoClient
from pymongo.errors import DuplicateKeyError
from pydantic import BaseModel, Field
from typing import Annotated
from urllib.request import urlopen
from urllib.error import HTTPError, URLError
client = MongoClient(os.environ["MONGO_URI"], serverSelectionTimeoutMS=5000)
coleccion = client.tienda_resenas.resenas
@app.get("/health")
def health():
    client.admin.command("ping")
    coleccion.create_index([("producto_id",1),("usuario_id",1)], unique=True)
    return {"status":"ok"}
class Resena(BaseModel):
    producto_id: int = Field(gt=0, strict=True)
    usuario_id: int = Field(gt=0, strict=True)
    calificacion: int = Field(ge=1, le=5, strict=True)
    comentario: str = Field(min_length=1, max_length=500)
@app.get("/api/resenas/producto/{producto_id}")
def listar(producto_id: int):
    rows = list(coleccion.find({"producto_id":producto_id},{"_id":0}).sort("_id",-1))
    return {"resenas":rows,"promedio":round(sum(x["calificacion"] for x in rows)/len(rows),1) if rows else 0}
@app.post("/api/resenas", status_code=201)
def crear(data: Resena, authorization: Annotated[str | None, Header()] = None):
    if int(auth(authorization)["sub"]) != data.usuario_id: raise HTTPException(403,"Acceso denegado")
    if not data.comentario.strip(): raise HTTPException(400,"Comentario vacío")
    try:
        with urlopen(f"http://api-productos:8002/api/productos/{data.producto_id}", timeout=5): pass
    except HTTPError as e:
        raise HTTPException(404 if e.code == 404 else 503,"Producto no disponible")
    except (URLError, TimeoutError): raise HTTPException(503,"Catálogo no disponible")
    doc = data.model_dump(); doc["comentario"] = doc["comentario"].strip()
    try: coleccion.insert_one(doc)
    except DuplicateKeyError: raise HTTPException(409,"Ya publicaste una reseña de este producto")
    doc.pop("_id",None); return doc
