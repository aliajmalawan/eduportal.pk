<?php
/**
 * EduPortal REST API — v1 front controller.
 *
 * Every /api/v1/* request is routed here by api/v1/.htaccess. The platform
 * lives in includes/api/ (core.php: auth, rate limits, logging, routing;
 * leads.php / blogs.php / jobs.php / applications.php: resources).
 * See API_DOCUMENTATION.md (and api/v1/openapi.json) for the reference.
 */
require_once dirname(__DIR__, 2) . '/includes/api/core.php';
api_run();
