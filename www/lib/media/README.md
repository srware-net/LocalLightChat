# Media subsystem

`lib/media` owns media-reference handling and provider-specific execution/analyzer code. `api.php` should orchestrate requests, not learn model-specific ComfyUI node layouts.

## ComfyUI workflow analysis

`comfyui/WorkflowAnalyzer.php` produces a persisted `BindingPlan` from an API-format workflow. Runtime execution normally consumes that stored plan; analysis is not repeated on every render.

A workflow plan can expose multiple actions (`generate`, `edit`). This is how dual-mode workflows such as HiDream O1 are represented without inventing a third tool.

### Family adapters

Model/workflow-specific semantics live in `comfyui/Adapters/`. An adapter should only claim a workflow when it has a strong signature (custom encoder, checkpoint/UNET family, explicit mode node, etc.). The adapter returns exact semantic bindings plus flags telling the generic analyzer which categories it already owns.

Current adapters include Qwen Image 2.1, ERNIE Image, Boogu Image, Krea2 Turbo, Lens Turbo, SDXL Turbo, JoyAI Image Edit, MageFlow Edit, FireRed Image Edit, Z-Image base/turbo, Flux2 generation/edit and HiDream O1.

Important examples:

- Prompt enhancers: bind the user-facing prompt source before the enhancer rather than replacing the final CLIP text.
- Switch-controlled steps/CFG: bind the currently active primitive source and preserve the sampler/scheduler link.
- Shared dimensions: bind an upstream source used by every relevant consumer instead of disconnecting one downstream node.
- Dual-mode workflows: add an unconditional static binding that puts the workflow in the action's mode.

### Binding format

Classic parameter binding:

```json
{
  "param": "steps",
  "selector": {"id": "12", "class_type": "KSampler", "has_inputs": ["steps"]},
  "path": ["inputs", "steps"],
  "cast": "int"
}
```

`path` may be a string for legacy plans or an array. Array paths are preferred when a ComfyUI input name itself contains dots, e.g. `resize_type.megapixels`.

Static action binding:

```json
{
  "selector": {"id": "154", "class_type": "PrimitiveBoolean", "has_inputs": ["value"]},
  "path": ["inputs", "value"],
  "value": true,
  "cast": "bool"
}
```

A static binding can be conditional on explicit tool parameters with `when_any_params` or `when_all_params`. MageFlow uses this so an explicit width/height override disables its baked `Match Input Size` switch, while normal runs preserve the workflow setting.

## Regression fixtures

`comfyui/tests/run.php` covers current production workflows and the supplied model-family fixtures. When adding an adapter, add semantic assertions that prove the intended upstream control is changed and downstream graph links stay intact.

### ComfyUI live execution

`ComfyUI\Runner` keeps `/history/{prompt_id}` as the authoritative output/completion fallback, but also opens `/ws?clientId=…` before queueing a workflow. Live WebSocket events are normalized into the existing Agent Activity stream:

- `executing` → current workflow node (`_meta.title`, then `class_type` fallback)
- `progress` / `progress_state` → current node plus real `value / max` progress when meaningful
- `execution_error` → immediate node-specific failure instead of waiting for the workflow timeout
- `execution_interrupted` → cancellation
- `execution_success` → finalization while `/history` supplies the actual output descriptors

Binary preview frames are deliberately consumed but ignored for now.

Each queued prompt gets an opaque, user-scoped cancellation token. The browser never receives the ComfyUI base URL. `comfyui_cancel` resolves that token server-side and prefers ComfyUI's atomic `POST /api/jobs/{prompt_id}/cancel`; older servers fall back to verified `/queue` deletion or `/interrupt` for the matching running prompt.

### ComfyUI video workflows

Video uses the same API-format paste-and-bind approach as image generation. There are no bundled production workflow templates. Video profiles have their own URL, timeout, workflow JSON, optional manual bindings, and optional parameter defaults. A blank profile is valid but does not enable video generation.

- `VideoAdapters/` contains PHP family adapters; `LTX25Adapter.php` recognizes the direct and two-stage LTX 2.5 T2V graphs.
- `VideoWorkflowAnalyzer.php` first tries the video adapter registry, then supplements unclaimed parameters using conservative generic detection. If no adapter matches or an adapter throws, generic analysis is used. Ambiguous parameters are not guessed; manual bindings can resolve them.
- `VideoWorkflow.php` validates profiles and executes the binding plan using the shared `BindingExecutor`. Saved bindings are validated against the current graph; the automatic plan is refreshed on validation. Explicit overrides do not replace unrelated graph nodes or links.
- `comfyui_analyze` accepts `mode: "video"` for the Auto-detect button. A workflow with no detected prompt binding is saveable but not runnable until a prompt binding is provided.
- Text-to-video MP4/WebM output only for now. `Runner::runVideos` handles execution and output; the LTX workflow retains its audio and upscale paths.

### stable-diffusion.cpp video

Select **stable-diffusion.cpp** under Settings → Video, independently for Text to Video and Image to Video. Set the server root (for example `http://127.0.0.1:1234`; `/v1` or `/sdcpp/v1` suffixes are also accepted). This is the address as seen by the PHP server. Use a recent `sd-server` that exposes the native API and has a compatible video model configured. Model/component selection is done on the SD.cpp server; this adapter does not switch recipes automatically. The image provider settings remain independent.

- `SdCppVideo.php` uses `GET /sdcpp/v1/capabilities`, `POST /sdcpp/v1/vid_gen`, `GET /sdcpp/v1/jobs/{id}` and best-effort `POST /sdcpp/v1/jobs/{id}/cancel`. Official API reference: https://github.com/leejet/stable-diffusion.cpp/blob/master/examples/server/api.md
- Optional fields preserve the loaded model's defaults when left blank. Explicit user overrides for size, duration/frame count, FPS, seed, steps, CFG and negative prompt take precedence. The server handles model-specific frame alignment. Duration uses configured or advertised FPS. Advanced settings include high-noise steps, MoE boundary, sampler, scheduler, guidance, flow shift and spatial/temporal VAE tiling.
- I2V resolves owned chat image references (PNG, JPEG or WebP, up to 10 MiB each) to `init_image` and optionally `end_image`. Select both frames only when the model supports it.
- Automatic output prefers MP4 when advertised, otherwise WebM. MP4 requires an FFmpeg-capable server. Generated media (including model-generated audio in the container) is stored as a regular chat video attachment. The native job result embeds base64, so the adapter limits the encoded response to 90 MiB and applies a lower cap based on available PHP memory. The video itself is limited to 66 MiB before PHP memory constraints. No animated WebP/AVI fallback, server-side model switching, persistent SD.cpp job history or cross-request resume is provided. Disconnects, timeouts and polling errors request cancellation; cancellation is best effort. A failed submission is never automatically retried.
- The existing per-mode video configuration JSON contains the selected provider and an independent `sdcpp` object. This preserves existing ComfyUI/OpenRouter configurations and global media inheritance without a database migration. The SD.cpp API key is optional and masked for inherited settings.
- Run `php lib/media/tests/sdcpp_video.php` for normalization, payload, mock job lifecycle, I2V reference and failure/cancellation tests. A real SD.cpp video server is required for end-to-end rendering and playback verification.
