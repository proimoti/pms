<?php

namespace App\Enums;

/**
 * Как се дели сметката на абонат с няколко имота (решено 08.12.2026):
 * по съотношението при вноса, или по суми, въведени след вноса (сметката
 * чака разбивка).
 */
enum UtilitySplitMethod: string
{
    case Ratio = 'ratio';
    case Amounts = 'amounts';
}
