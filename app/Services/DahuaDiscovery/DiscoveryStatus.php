<?php

namespace App\Services\DahuaDiscovery;

enum DiscoveryStatus: string
{
    case Ok = 'ok';
    case Unknown = 'unknown';
    case Unsupported = 'unsupported';
    case Denied = 'permission_denied';
    case AuthenticationFailed = 'authentication_failed';
    case Blocked = 'address_denied';
    case Offline = 'unreachable';
    case Invalid = 'invalid_response';
    case SnapshotUnavailable = 'snapshot_unavailable';

    public function message(): string
    {
        return match ($this) {
            self::Ok => 'Устройство доступно.',
            self::Unknown => 'Недостаточно данных.',
            self::Unsupported => 'Устройство не поддерживает этот запрос.',
            self::Denied => 'Недостаточно прав.',
            self::AuthenticationFailed => 'Проверьте логин и пароль устройства.',
            self::Blocked => 'Адрес не разрешён политикой сервера.',
            self::Offline => 'Устройство не отвечает или защищённое соединение недоступно.',
            self::Invalid => 'Устройство вернуло некорректный ответ.',
            self::SnapshotUnavailable => 'Снимок недоступен.',
        };
    }
}
