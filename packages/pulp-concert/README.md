# Pulp Concert

Extension for the Pulp library to parse and process Concert / OCPI2 (OCIT-C) XML data.

## Features

- **OCPI2 / OCIT-C transport helpers:**
  - `PulpConcert::srcOcpi2()`: fetch an OCPI2 `objectType` via direct SOAP (`mapsight/pulp-soap`) or a Bearer-authenticated HTTP relay.
  - `PulpConcert::unwrapSoapDataList()`: unwrap SOAP `Body/getResponse/dataList` into a `SimpleXMLElement`.
  - `OpenMapsight\pulpconcert\Ocpi2\Ocpi2SoapRelay`: reusable, allowlisted HTTP-to-SOAP relay for deployments whose worker host cannot reach the OCPI2 SOAP server directly.
- **Multi-domain Data Support:**
  - **Traffic Data:** Parse flow, speed, sub-sections, Level-of-Service (LOS), and traffic messages, plus `LosUtils` label/ordering/jam-geometry helpers.
  - **Parking Data:** Extract parking occupancy, availability, and status.
  - **Traffic Light Status:** Monitor the status of traffic signals.
- **Data Merging:** Merge parsed data into GeoJSON or KML formats.
- **Coordinate Projection:** Handle coordinate system transformations for the parsed data.

## OCPI2 Example

```php
use OpenMapsight\Pulp;
use OpenMapsight\PulpConcert;
use OpenMapsight\PulpXML;

$ocpi2Config = [
    'proxyUrl' => getenv('OCPI2_SOAP_PROXY_URL'),
    'proxyKey' => getenv('OCPI2_SOAP_PROXY_KEY'),
    // Or direct SOAP:
    // 'apiUrl' => getenv('OCPI2_API_URL'),
    // 'username' => getenv('OCPI2_USERNAME'),
    // 'password' => getenv('OCPI2_PASSWORD'),
];

Pulp::start()
    ->pipe(PulpConcert::srcOcpi2('parking.xml', 'ParkingFacility_Values', $ocpi2Config))
    ->pipe(PulpXML::stripXmlNamespaces())
    ->pipe(PulpXML::parseSimpleXML())
    ->pipe(PulpConcert::unwrapSoapDataList())
    ->pipe(PulpConcert::parseParkingData())
    ->run();
```
