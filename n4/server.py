#!/usr/bin/env python3
"""Small contract-first SOAP 1.1 demo for the irrigation service."""

from datetime import datetime, timezone
from html import escape
from html.parser import HTMLParser
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
import re
from urllib.parse import urlsplit
import uuid


SOAP_NS = "http://schemas.xmlsoap.org/soap/envelope/"
SERVICE_NS = "urn:serre-connectee:arrosage"
WSDL_PATH = Path(__file__).with_name("service.wsdl")
REQUEST_ID_PATTERN = re.compile(
    r"[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[1-8][0-9a-fA-F]{3}-"
    r"[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}\Z"
)
MAX_BODY_SIZE = 64 * 1024


class SoapClientFault(Exception):
    def __init__(self, code: str, message: str) -> None:
        super().__init__(message)
        self.code = code


class IrrigationSoapServer(HTTPServer):
    def __init__(self, address: tuple[str, int], handler: type[BaseHTTPRequestHandler]) -> None:
        super().__init__(address, handler)
        self.commands_by_request: dict[str, dict[str, str | int]] = {}


class SoapXmlParser(HTMLParser):
    """Parse the small, structurally restricted SOAP payload without Expat."""

    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.roots: list[dict[str, object]] = []
        self.stack: list[dict[str, object]] = []

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        original_tag = re.match(r"<([A-Za-z][A-Za-z0-9_.:-]*)", self.get_starttag_text())
        if original_tag is None:
            raise ValueError("Nom de balise XML invalide.")
        node: dict[str, object] = {
            "name": original_tag.group(1),
            "attrs": dict(attrs),
            "children": [],
            "text": [],
        }
        if self.stack:
            children = self.stack[-1]["children"]
            assert isinstance(children, list)
            children.append(node)
        else:
            self.roots.append(node)
        self.stack.append(node)

    def handle_startendtag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        self.handle_starttag(tag, attrs)
        self.handle_endtag(tag)

    def handle_endtag(self, tag: str) -> None:
        if not self.stack or str(self.stack[-1]["name"]).casefold() != tag.casefold():
            raise ValueError("Balises XML mal imbriquees.")
        self.stack.pop()

    def handle_data(self, data: str) -> None:
        if self.stack:
            text = self.stack[-1]["text"]
            assert isinstance(text, list)
            text.append(data)
        elif data.strip():
            raise ValueError("Texte inattendu hors de l'enveloppe SOAP.")

    def handle_decl(self, decl: str) -> None:
        raise ValueError("Les declarations XML ne sont pas acceptees.")

    def handle_comment(self, data: str) -> None:
        raise ValueError("Les commentaires XML ne sont pas acceptes.")

    def handle_pi(self, data: str) -> None:
        declaration = data.removesuffix("?")
        if not re.fullmatch(
            r"""xml\s+version=["']1\.[0-9]["'](?:\s+encoding=["'][A-Za-z0-9._-]+["'])?\s*""",
            declaration,
        ):
            raise ValueError("Instruction de traitement XML invalide.")

    def handle_entityref(self, name: str) -> None:
        raise ValueError(f"Entite XML non acceptee : {name}.")

    def handle_charref(self, name: str) -> None:
        raise ValueError("References numeriques XML non acceptees.")

    def parse(self, payload: str) -> dict[str, object]:
        self.feed(payload)
        self.close()
        if self.stack or len(self.roots) != 1:
            raise ValueError("Document XML incomplet ou contenant plusieurs racines.")
        return self.roots[0]


def node_children(node: dict[str, object]) -> list[dict[str, object]]:
    children = node["children"]
    assert isinstance(children, list)
    return children


def node_text(node: dict[str, object]) -> str:
    text = node["text"]
    assert isinstance(text, list)
    return "".join(text).strip()


def local_name(node: dict[str, object], namespaces: dict[str, str]) -> tuple[str, str]:
    name = node["name"]
    assert isinstance(name, str)
    if ":" not in name:
        return "", name
    prefix, name = name.split(":", 1)
    if prefix not in namespaces:
        raise ValueError("Prefixe XML non declare.")
    return namespaces[prefix], name


def response_xml(content: str, status: int = 200) -> tuple[int, bytes]:
    body = (
        '<?xml version="1.0" encoding="UTF-8"?>'
        f'<soap:Envelope xmlns:soap="{SOAP_NS}" xmlns:tns="{SERVICE_NS}">'
        f"<soap:Body>{content}</soap:Body></soap:Envelope>"
    ).encode("utf-8")
    return status, body


def build_fault(fault: SoapClientFault) -> tuple[int, bytes]:
    message = escape(str(fault))
    content = (
        "<soap:Fault><faultcode>soap:Client</faultcode>"
        f"<faultstring>{message}</faultstring><detail>"
        "<tns:DemanderArrosageFault>"
        f"<tns:code>{escape(fault.code)}</tns:code>"
        f"<tns:message>{message}</tns:message>"
        "</tns:DemanderArrosageFault></detail></soap:Fault>"
    )
    return response_xml(content, status=500)


class SoapRequestHandler(BaseHTTPRequestHandler):
    server: IrrigationSoapServer

    def do_GET(self) -> None:
        parsed = urlsplit(self.path)
        if parsed.path != "/ws/arrosage" or parsed.query.lower() != "wsdl":
            self.send_error(404)
            return
        try:
            wsdl = WSDL_PATH.read_bytes()
        except OSError as error:
            self.send_error(500, f"Unable to read service WSDL: {error}")
            return
        self.send_response(200)
        self.send_header("Content-Type", "text/xml; charset=utf-8")
        self.send_header("Content-Length", str(len(wsdl)))
        self.end_headers()
        self.wfile.write(wsdl)

    def do_POST(self) -> None:
        if urlsplit(self.path).path != "/ws/arrosage":
            self.send_error(404)
            return
        try:
            status, body = self._handle_soap_request()
        except SoapClientFault as fault:
            status, body = build_fault(fault)
        except ValueError as error:
            status, body = build_fault(SoapClientFault("EntreeInvalide", str(error)))
        self.send_response(status)
        self.send_header("Content-Type", "text/xml; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _handle_soap_request(self) -> tuple[int, bytes]:
        try:
            content_length = int(self.headers.get("Content-Length", "0"))
        except ValueError as error:
            raise SoapClientFault("EntreeInvalide", "Content-Length invalide.") from error
        if content_length <= 0 or content_length > MAX_BODY_SIZE:
            raise SoapClientFault("EntreeInvalide", "Taille de requete invalide.")
        raw_body = self.rfile.read(content_length)
        if b"<!DOCTYPE" in raw_body.upper() or b"<!ENTITY" in raw_body.upper():
            raise SoapClientFault("EntreeInvalide", "Les declarations XML ne sont pas acceptees.")

        parser = SoapXmlParser()
        envelope = parser.parse(raw_body.decode("utf-8"))
        namespaces_raw = envelope["attrs"]
        assert isinstance(namespaces_raw, dict)
        if any(not key.startswith("xmlns:") for key in namespaces_raw):
            raise SoapClientFault("EntreeInvalide", "Attribut XML inattendu.")
        namespaces = {key[6:]: value for key, value in namespaces_raw.items()}
        if None in namespaces.values():
            raise SoapClientFault("EntreeInvalide", "Declaration de namespace invalide.")
        if namespaces.get("soap") != SOAP_NS or namespaces.get("tns") != SERVICE_NS:
            raise SoapClientFault("EntreeInvalide", "Namespaces SOAP ou service invalides.")
        if local_name(envelope, namespaces) != (SOAP_NS, "Envelope"):
            raise SoapClientFault("EntreeInvalide", "Enveloppe SOAP 1.1 attendue.")
        envelope_children = node_children(envelope)
        if len(envelope_children) != 1 or node_text(envelope):
            raise SoapClientFault("EntreeInvalide", "Enveloppe SOAP invalide.")
        body = envelope_children[0]
        if local_name(body, namespaces) != (SOAP_NS, "Body") or node_text(body):
            raise SoapClientFault("EntreeInvalide", "Le corps SOAP est invalide.")
        body_children = node_children(body)
        if len(body_children) != 1:
            raise SoapClientFault("EntreeInvalide", "Le corps SOAP doit contenir une operation.")
        operation = body_children[0]
        if local_name(operation, namespaces) != (SERVICE_NS, "DemanderArrosage"):
            raise SoapClientFault("OperationInconnue", "Operation SOAP inconnue.")

        children = node_children(operation)
        expected_fields = ["serreId", "dureeSecondes", "requestId"]
        if (
            node_text(operation)
            or [local_name(child, namespaces) for child in children]
            != [(SERVICE_NS, name) for name in expected_fields]
            or any(node_children(child) or node_text(child) == "" for child in children)
            or any(child["attrs"] for child in children)
        ):
            raise SoapClientFault("EntreeInvalide", "Les champs de la requete sont invalides.")

        greenhouse_id_text = node_text(children[0])
        duration_text = node_text(children[1])
        request_id = node_text(children[2])
        if not re.fullmatch(r"[1-9][0-9]{0,8}", greenhouse_id_text):
            raise SoapClientFault("SerreInvalide", "serreId doit etre un entier positif.")
        if not re.fullmatch(r"[0-9]+", duration_text):
            raise SoapClientFault("DureeInvalide", "dureeSecondes doit etre un entier.")
        duration = int(duration_text)
        if not 1 <= duration <= 3600:
            raise SoapClientFault("DureeInvalide", "La duree doit etre comprise entre 1 et 3600 secondes.")
        if not REQUEST_ID_PATTERN.fullmatch(request_id):
            raise SoapClientFault("RequestIdInvalide", "requestId doit etre un UUID valide.")

        greenhouse_id = int(greenhouse_id_text)
        existing = self.server.commands_by_request.get(request_id)
        if existing is not None:
            if existing["serreId"] != greenhouse_id or existing["dureeSecondes"] != duration:
                raise SoapClientFault("ConflitDemande", "requestId deja utilise avec des parametres differents.")
            command = existing
        else:
            command = {
                "commandeId": str(uuid.uuid4()),
                "actionneurId": "actionneur-demo-001",
                "etat": "pending",
                "creeLe": datetime.now(timezone.utc).isoformat(timespec="seconds").replace("+00:00", "Z"),
                "serreId": greenhouse_id,
                "dureeSecondes": duration,
            }
            self.server.commands_by_request[request_id] = command

        fields = "".join(
            f"<tns:{field}>{escape(str(command[field]))}</tns:{field}>"
            for field in ("commandeId", "actionneurId", "etat", "creeLe")
        )
        return response_xml(f"<tns:DemanderArrosageResponse>{fields}</tns:DemanderArrosageResponse>")

    def log_message(self, _format: str, *_args: object) -> None:
        return


def main() -> None:
    server = IrrigationSoapServer(("127.0.0.1", 8000), SoapRequestHandler)
    print("SOAP Arrosage disponible sur http://localhost:8000/ws/arrosage?wsdl", flush=True)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()


if __name__ == "__main__":
    main()
