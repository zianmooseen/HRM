<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

class EmployeeVersionConflict extends HttpException
{
    public function __construct()
    {
        parent::__construct(409, 'This employee record has changed. Reload the latest information before saving again.');
    }
}
