<?php

namespace App\Http\Controllers\Api\Portal;

use App\Domain\CustomerPortal\PortalDashboard;
use App\Domain\CustomerPortal\PortalProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Who is signed in, and the home page (docs/customer-portal/CONTRACT.md section 5). */
class HomeController extends PortalApiController
{
    public function me(Request $request): JsonResponse
    {
        return $this->ok('Signed in.', PortalProfile::me($this->who($request)));
    }

    public function dashboard(Request $request): JsonResponse
    {
        return $this->ok('Dashboard.', PortalDashboard::build($this->who($request)));
    }
}
