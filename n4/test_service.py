import threading
import unittest
from http.client import HTTPConnection
import re

from server import IrrigationSoapServer, SoapRequestHandler


SOAP_NS = "http://schemas.xmlsoap.org/soap/envelope/"
SERVICE_NS = "urn:serre-connectee:arrosage"
REQUEST_ID = "123e4567-e89b-42d3-a456-426614174000"


def request_xml(duration: int = 60, request_id: str = REQUEST_ID) -> bytes:
    return f"""<?xml version="1.0" encoding="UTF-8"?>
<soap:Envelope xmlns:soap="{SOAP_NS}" xmlns:tns="{SERVICE_NS}">
  <soap:Body>
    <tns:DemanderArrosage>
      <tns:serreId>42</tns:serreId>
      <tns:dureeSecondes>{duration}</tns:dureeSecondes>
      <tns:requestId>{request_id}</tns:requestId>
    </tns:DemanderArrosage>
  </soap:Body>
</soap:Envelope>""".encode()


class IrrigationSoapServerTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.server = IrrigationSoapServer(("127.0.0.1", 0), SoapRequestHandler)
        cls.thread = threading.Thread(
            target=cls.server.serve_forever,
            kwargs={"poll_interval": 0.01},
            daemon=True,
        )
        cls.thread.start()
        cls.port = cls.server.server_address[1]

    @classmethod
    def tearDownClass(cls) -> None:
        cls.server.shutdown()
        cls.thread.join()
        cls.server.server_close()

    def post(self, payload: bytes) -> tuple[int, bytes]:
        connection = HTTPConnection("127.0.0.1", self.port)
        connection.request("POST", "/ws/arrosage", payload, {"Content-Type": "text/xml; charset=utf-8"})
        response = connection.getresponse()
        body = response.read()
        status = response.status
        connection.close()
        return status, body

    def test_valid_request_returns_contract_response(self) -> None:
        status, response = self.post(request_xml())
        self.assertEqual(status, 200)
        self.assertIn(b"<tns:DemanderArrosageResponse>", response)
        self.assertIn(b"<tns:etat>pending</tns:etat>", response)
        self.assertIn(b"<tns:actionneurId>actionneur-demo-001</tns:actionneurId>", response)

    def test_invalid_duration_returns_soap_client_fault_over_http_500(self) -> None:
        status, response = self.post(request_xml(duration=3601))
        self.assertEqual(status, 500)
        self.assertIn(b"<faultcode>soap:Client</faultcode>", response)
        self.assertEqual(
            re.search(rb"<tns:code>([^<]+)</tns:code>", response).group(1).decode(),
            "DureeInvalide",
        )

    def test_request_id_is_idempotent_and_conflicts_are_rejected(self) -> None:
        status_first, first = self.post(request_xml())
        status_replay, replay = self.post(request_xml())
        self.assertEqual((status_first, status_replay), (200, 200))
        self.assertEqual(
            re.search(rb"<tns:commandeId>([^<]+)</tns:commandeId>", first).group(1),
            re.search(rb"<tns:commandeId>([^<]+)</tns:commandeId>", replay).group(1),
        )
        status_conflict, conflict = self.post(request_xml(duration=61))
        self.assertEqual(status_conflict, 500)
        self.assertEqual(
            re.search(rb"<tns:code>([^<]+)</tns:code>", conflict).group(1).decode(),
            "ConflitDemande",
        )

    def test_wsdl_is_available_at_contract_address(self) -> None:
        connection = HTTPConnection("127.0.0.1", self.port)
        connection.request("GET", "/ws/arrosage?wsdl")
        response = connection.getresponse()
        wsdl = response.read()
        self.assertEqual(response.status, 200)
        self.assertIn(b'targetNamespace="urn:serre-connectee:arrosage"', wsdl)
        connection.close()


if __name__ == "__main__":
    unittest.main()
