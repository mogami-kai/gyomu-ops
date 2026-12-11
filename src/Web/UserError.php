<?php
declare(strict_types=1);

namespace App\Web;

/** 使う人に見せる理由つきで、操作を止める */
final class UserError extends \RuntimeException
{
}
