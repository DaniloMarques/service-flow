<?php

// Operations of docs/architecture/api/openapi/openapi.yaml that have no route yet, by operationId.
// The route conformance test (tests/Feature/Contract/RouteConformanceTest.php) requires this list to be exactly the set of
// contract operations without a route: a route that appears while its line is still here, or a line that names an operation
// the contract does not have, fails the test. The list only shrinks.

return [
    // Customers
    'listCustomerWorkOrders',
    // Dashboard
    'getDashboard',
    // Technicians
    'listTechnicianWorkOrders',
    // Work orders
    'listWorkOrders',
    'createWorkOrder',
    'getWorkOrderBoard',
    'getWorkOrderBoardColumn',
    'getWorkOrder',
    'updateWorkOrder',
    'listWorkOrderHistory',
    'reassignWorkOrder',
    'rescheduleWorkOrder',
    'updateWorkOrderResult',
    'transitionWorkOrder',
    // Work order attachments
    'listWorkOrderAttachments',
    'createWorkOrderAttachment',
    'getWorkOrderAttachment',
    'deleteWorkOrderAttachment',
    'confirmWorkOrderAttachment',
    'getWorkOrderAttachmentContent',
    // Work order comments
    'listWorkOrderComments',
    'createWorkOrderComment',
    // Work order materials
    'listWorkOrderMaterials',
    'createWorkOrderMaterial',
    'updateWorkOrderMaterial',
    'deleteWorkOrderMaterial',
];
