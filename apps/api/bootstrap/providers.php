<?php

use App\Modules\Catalog\CatalogServiceProvider;
use App\Modules\Customers\CustomersServiceProvider;
use App\Modules\Files\FilesServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Reporting\ReportingServiceProvider;
use App\Modules\Tenancy\TenancyServiceProvider;
use App\Modules\Workforce\WorkforceServiceProvider;
use App\Modules\WorkOrders\WorkOrdersServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    TenancyServiceProvider::class,
    IdentityServiceProvider::class,
    FilesServiceProvider::class,
    CustomersServiceProvider::class,
    CatalogServiceProvider::class,
    WorkforceServiceProvider::class,
    WorkOrdersServiceProvider::class,
    ReportingServiceProvider::class,
];
