<?php

namespace App\Enums;

enum HeartbeatPingStatus: string
{
    case SUCCESS = 'success';
    case FAIL = 'fail';
    case START = 'start';
}
