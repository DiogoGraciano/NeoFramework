<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

/** Tipos de visibilidade/controle de acesso de um canal de broadcasting. */
enum ChannelType: string
{
    case Public = 'public';
    case Private = 'private';
    case Presence = 'presence';
}
