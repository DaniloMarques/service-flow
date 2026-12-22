<?php

// Operations of docs/architecture/api/openapi/openapi.yaml that have no route yet, by operationId. None remain.
// The route conformance test (tests/Feature/Contract/RouteConformanceTest.php) requires this list to be exactly the set of
// contract operations without a route: a route that appears while its line is still here, or a line that names an operation
// the contract does not have, fails the test. The list only shrinks.

return [
];
