<?php
declare(strict_types=1);

namespace NeoFramework\Inspector;

enum EntryType: string
{
    case Request = 'request';
    case Query = 'query';
    case Cache = 'cache';
    case Job = 'job';
    case Exception = 'exception';
    case Auth = 'auth';
    case Mail = 'mail';
    case HttpClient = 'http_client';
}
