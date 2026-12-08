<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

use InvalidArgumentException;

/** Representa um canal de broadcasting classificado como público, privado ou de presença. */
final readonly class Channel
{
    private const PRIVATE_PREFIX = 'private-';
    private const PRESENCE_PREFIX = 'presence-';

    public function __construct(
        public string $name,
        public ChannelType $type = ChannelType::Public,
    ) {
        if ($name === '' || trim($name) === '' || preg_match('/[\r\n]/', $name) === 1) {
            throw new InvalidArgumentException('Channel name cannot be empty or contain line breaks.');
        }
    }

    public static function parse(string $name): self
    {
        if ($name === '' || trim($name) === '' || preg_match('/[\r\n]/', $name) === 1) {
            throw new InvalidArgumentException('Channel name cannot be empty or contain line breaks.');
        }

        if (str_starts_with($name, self::PRIVATE_PREFIX)) {
            if ($name === self::PRIVATE_PREFIX) {
                throw new InvalidArgumentException('Private channel name cannot be empty after "private-" prefix.');
            }

            return new self($name, ChannelType::Private);
        }

        if (str_starts_with($name, self::PRESENCE_PREFIX)) {
            if ($name === self::PRESENCE_PREFIX) {
                throw new InvalidArgumentException('Presence channel name cannot be empty after "presence-" prefix.');
            }

            return new self($name, ChannelType::Presence);
        }

        return new self($name, ChannelType::Public);
    }

    public static function public(string $name): self
    {
        return new self($name, ChannelType::Public);
    }

    public static function private(string $name): self
    {
        $normalized = str_starts_with($name, self::PRIVATE_PREFIX) ? $name : self::PRIVATE_PREFIX . $name;

        return self::parse($normalized);
    }

    public static function presence(string $name): self
    {
        $normalized = str_starts_with($name, self::PRESENCE_PREFIX) ? $name : self::PRESENCE_PREFIX . $name;

        return self::parse($normalized);
    }

    public function baseName(): string
    {
        if ($this->type === ChannelType::Private && str_starts_with($this->name, self::PRIVATE_PREFIX)) {
            return substr($this->name, strlen(self::PRIVATE_PREFIX));
        }

        if ($this->type === ChannelType::Presence && str_starts_with($this->name, self::PRESENCE_PREFIX)) {
            return substr($this->name, strlen(self::PRESENCE_PREFIX));
        }

        return $this->name;
    }

    public function isPrivate(): bool
    {
        return $this->type === ChannelType::Private;
    }

    public function isPresence(): bool
    {
        return $this->type === ChannelType::Presence;
    }

    public function isPublic(): bool
    {
        return $this->type === ChannelType::Public;
    }
}
