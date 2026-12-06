<?php
declare(strict_types=1);
namespace LLC\Media\ComfyUI\VideoAdapters;

final class VideoAdapterRegistry {
    /** @return \LLC\Media\ComfyUI\Adapters\AdapterInterface[] */
    public static function defaults(): array { return [new LTX25Adapter(), new MiniMaxH3VideoAdapter(), new Wan22VideoAdapter(), new HunyuanVideo15Adapter()]; }
}
