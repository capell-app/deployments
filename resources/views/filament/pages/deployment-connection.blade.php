<x-filament-panels::page>
    <div class="space-y-6">
        @if ($this::canManageConnections())
            <div class="grid gap-4 md:grid-cols-4">
                <label
                    class="grid gap-2 text-sm font-medium text-gray-950 dark:text-white"
                >
                    {{ __('capell-deployments::plugins.deployment_connection.repo_owner_label') }}
                    <input
                        type="text"
                        wire:model.live.debounce.300ms="repoOwner"
                        class="fi-input focus:ring-primary-600 dark:focus:ring-primary-500 block w-full rounded-lg border-none bg-white px-3 py-2 text-base text-gray-950 shadow-sm ring-1 ring-gray-950/10 transition duration-75 outline-none placeholder:text-gray-400 focus:ring-2 sm:text-sm dark:bg-white/5 dark:text-white dark:ring-white/20"
                    />
                </label>
                <label
                    class="grid gap-2 text-sm font-medium text-gray-950 dark:text-white"
                >
                    {{ __('capell-deployments::plugins.deployment_connection.repo_name_label') }}
                    <input
                        type="text"
                        wire:model.live.debounce.300ms="repoName"
                        class="fi-input focus:ring-primary-600 dark:focus:ring-primary-500 block w-full rounded-lg border-none bg-white px-3 py-2 text-base text-gray-950 shadow-sm ring-1 ring-gray-950/10 transition duration-75 outline-none placeholder:text-gray-400 focus:ring-2 sm:text-sm dark:bg-white/5 dark:text-white dark:ring-white/20"
                    />
                </label>
                <label
                    class="grid gap-2 text-sm font-medium text-gray-950 dark:text-white"
                >
                    {{ __('capell-deployments::plugins.deployment_connection.default_branch_label') }}
                    <input
                        type="text"
                        wire:model.live.debounce.300ms="defaultBranch"
                        class="fi-input focus:ring-primary-600 dark:focus:ring-primary-500 block w-full rounded-lg border-none bg-white px-3 py-2 text-base text-gray-950 shadow-sm ring-1 ring-gray-950/10 transition duration-75 outline-none placeholder:text-gray-400 focus:ring-2 sm:text-sm dark:bg-white/5 dark:text-white dark:ring-white/20"
                    />
                </label>
                <label
                    class="grid gap-2 text-sm font-medium text-gray-950 dark:text-white"
                >
                    {{ __('capell-deployments::plugins.deployment_connection.install_policy_label') }}
                    <select
                        wire:model.live="installPolicy"
                        class="fi-select-input focus:ring-primary-600 dark:focus:ring-primary-500 block w-full rounded-lg border-none bg-white px-3 py-2 text-base text-gray-950 shadow-sm ring-1 ring-gray-950/10 transition duration-75 outline-none focus:ring-2 sm:text-sm dark:bg-white/5 dark:text-white dark:ring-white/20"
                    >
                        @foreach ($this->getInstallPolicyOptions() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>

            <div class="space-y-1 text-sm text-gray-500 dark:text-gray-400">
                <p>
                    {{ __('capell-deployments::plugins.deployment_connection.install_policy_help', ['branch' => $defaultBranch === '' ? 'main' : $defaultBranch]) }}
                </p>
                <p>
                    {{ __('capell-deployments::plugins.deployment_connection.install_policy_checks', ['status' => __('capell-deployments::plugins.deployment_connection.publish_statuses.timed_out')]) }}
                </p>
            </div>

            @php($connectProviders = $this->getConnectProviders())

            <div class="flex flex-wrap gap-4">
                @foreach ($connectProviders as $connectProvider)
                    @if ($connectProvider['url'])
                        <a
                            href="{{ $connectProvider['url'] }}"
                            class="fi-btn fi-btn-size-md fi-color-primary fi-btn-color-primary"
                        >
                            {{ $connectProvider['label'] }}
                        </a>
                    @else
                        <button
                            type="button"
                            disabled
                            title="{{ $connectProvider['disabledReason'] }}"
                            class="fi-btn fi-btn-size-md fi-color-gray fi-btn-color-gray opacity-60"
                        >
                            {{ $connectProvider['label'] }}
                        </button>
                    @endif
                @endforeach
            </div>

            @foreach (collect($connectProviders)->pluck('disabledReason')->filter()->unique() as $disabledReason)
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ $disabledReason }}
                </p>
            @endforeach
        @endif

        @if ($this->hasMultipleConnections())
            <div
                role="alert"
                class="rounded-xl bg-warning-50 p-4 text-sm text-warning-700 ring-1 ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-400"
            >
                {{ __('capell-deployments::plugins.deployment_connection.multiple_connections_warning') }}
            </div>
        @endif

        {{-- Active connections --}}
        @foreach ($this->getConnections() as $connection)
            <div
                class="fi-section rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
            >
                <div class="flex items-center justify-between gap-4">
                    <div>
                        <h3
                            class="fi-section-header-heading text-base font-semibold"
                        >
                            {{ $connection->provider->getLabel() }}: {{ $connection->repoCoordinate() }}
                        </h3>
                        <p class="text-sm text-gray-500">{{ $connection->install_policy->getLabel() }}</p>
                        @if ($connection->needsReconnect())
                            <p
                                class="mt-2 text-sm text-danger-600 dark:text-danger-400"
                                role="status"
                            >
                                {{ __('capell-deployments::plugins.deployment_connection.needs_reconnect') }}
                            </p>
                        @endif
                    </div>
                    @if ($this::canManageConnections())
                        <button
                            wire:click="disconnect({{ $connection->id }})"
                            wire:confirm="{{ __('capell-deployments::plugins.deployment_connection.disconnect_confirm') }}"
                            class="fi-btn fi-btn-size-sm fi-color-danger fi-btn-color-danger"
                        >
                            {{ __('capell-deployments::plugins.deployment_connection.disconnect') }}
                        </button>
                    @endif
                </div>

                @if ($this::canManageConnections())
                    <form
                        wire:submit="saveConnectionSettings({{ $connection->id }})"
                        class="mt-4 flex flex-wrap items-end gap-4"
                    >
                        <label class="grid gap-2 text-sm">
                            {{ __('capell-deployments::plugins.deployment_connection.default_branch_label') }}
                            <input
                                type="text"
                                wire:model="connectionSettings.{{ $connection->id }}.default_branch"
                                class="fi-input rounded-lg"
                            />
                            @error('connectionSettings.' . $connection->id . '.default_branch')
                                <span
                                    role="alert"
                                    class="text-danger-600 dark:text-danger-400"
                                    >{{ $message }}</span
                                >
                            @enderror
                        </label>
                        <label class="grid gap-2 text-sm">
                            {{ __('capell-deployments::plugins.deployment_connection.install_policy_label') }}
                            <select
                                wire:model="connectionSettings.{{ $connection->id }}.install_policy"
                                class="fi-select-input rounded-lg"
                            >
                                @foreach ($this->getInstallPolicyOptions() as $value => $label)
                                    <option value="{{ $value }}">
                                        {{ $label }}
                                    </option>
                                @endforeach
                            </select>
                            @error('connectionSettings.' . $connection->id . '.install_policy')
                                <span
                                    role="alert"
                                    class="text-danger-600 dark:text-danger-400"
                                    >{{ $message }}</span
                                >
                            @enderror
                        </label>
                        <button
                            type="submit"
                            class="fi-btn fi-btn-size-sm fi-color-primary fi-btn-color-primary"
                        >
                            {{ __('capell-deployments::plugins.deployment_connection.save_settings') }}
                        </button>
                    </form>
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('capell-deployments::plugins.deployment_connection.install_policy_help', ['branch' => $connection->default_branch]) }}
                    </p>
                @endif

                @php($recentPublications = $this->getRecentPublications($connection))

                <div
                    class="mt-6 border-t border-gray-950/10 pt-4 dark:border-white/10"
                >
                    <h4
                        class="text-sm font-semibold text-gray-950 dark:text-white"
                    >
                        {{ __('capell-deployments::plugins.deployment_connection.recent_publishes') }}
                    </h4>

                    <p class="mt-2 text-sm text-gray-500">{{ __('capell-deployments::plugins.deployment_connection.checks_evidence') }}</p>

                    @if ($recentPublications->isEmpty())
                        <p class="mt-2 text-sm text-gray-500">
                            {{ __('capell-deployments::plugins.deployment_connection.no_recent_publishes') }}
                        </p>
                    @else
                        <div class="mt-3 overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <thead class="text-xs text-gray-500 uppercase">
                                    <tr>
                                        <th class="py-2 pr-4 font-medium">
                                            {{ __('capell-deployments::plugins.deployment_connection.package_column') }}
                                        </th>
                                        <th class="py-2 pr-4 font-medium">
                                            {{ __('capell-deployments::plugins.deployment_connection.status_column') }}
                                        </th>
                                        <th class="py-2 pr-4 font-medium">
                                            {{ __('capell-deployments::plugins.deployment_connection.reference_column') }}
                                        </th>
                                        <th class="py-2 font-medium">
                                            {{ __('capell-deployments::plugins.deployment_connection.published_column') }}
                                        </th>
                                        @if ($this::canManageConnections())
                                            <th class="py-2 font-medium">
                                                {{ __('capell-deployments::plugins.deployment_connection.actions_column') }}
                                            </th>
                                        @endif
                                    </tr>
                                </thead>
                                <tbody
                                    class="divide-y divide-gray-950/10 dark:divide-white/10"
                                >
                                    @foreach ($recentPublications as $publication)
                                        <tr>
                                            <td
                                                class="py-3 pr-4 font-medium text-gray-950 dark:text-white"
                                            >
                                                {{ $publication->composer_package }}
                                                @if ($publication->constraint)
                                                    <span class="text-gray-500">
                                                        {{ $publication->constraint }}
                                                    </span>
                                                @endif
                                            </td>
                                            <td
                                                class="py-3 pr-4 text-gray-600 dark:text-gray-300"
                                            >
                                                {{ $publication->statusLabel() }}
                                                @if ($publication->dry_run)
                                                    <p class="mt-2 text-xs">
                                                        {{ __('capell-deployments::plugins.deployment_connection.preview_checks') }}
                                                    </p>
                                                    <p class="mt-2 text-xs">
                                                        {{ __('capell-deployments::plugins.deployment_connection.preview_remaining_checks') }}
                                                    </p>
                                                @endif
                                            </td>
                                            <td
                                                class="py-3 pr-4 text-gray-600 dark:text-gray-300"
                                            >
                                                @if ($publication->pull_request_url)
                                                    <a
                                                        href="{{ $publication->pull_request_url }}"
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        class="text-primary-600 dark:text-primary-400 hover:underline"
                                                    >
                                                        {{ __('capell-deployments::plugins.deployment_connection.pull_request_reference', ['id' => $publication->pull_request_id ?? '']) }}
                                                    </a>
                                                @elseif ($publication->commit_sha)
                                                    <span
                                                        class="font-mono text-xs"
                                                    >
                                                        {{ Str::limit($publication->commit_sha, 12, '') }}
                                                    </span>
                                                @elseif ($publication->branch_name)
                                                    <span
                                                        class="font-mono text-xs"
                                                    >
                                                        {{ $publication->branch_name }}
                                                    </span>
                                                @else
                                                    <span class="text-gray-400">
                                                        {{ __('capell-deployments::plugins.deployment_connection.no_reference') }}
                                                    </span>
                                                @endif
                                            </td>
                                            <td
                                                class="py-3 text-gray-600 dark:text-gray-300"
                                            >
                                                {{ $publication->created_at?->diffForHumans() }}
                                            </td>
                                            @if ($this::canManageConnections())
                                                <td class="py-3">
                                                    @if ($this->canCancelPublication($publication))
                                                        <button
                                                            type="button"
                                                            wire:click="cancelPublication({{ $connection->id }}, {{ $publication->id }})"
                                                            wire:confirm="{{ __('capell-deployments::plugins.deployment_connection.cancel_publish_confirm') }}"
                                                            class="fi-btn fi-btn-size-xs fi-color-danger fi-btn-color-danger"
                                                        >
                                                            {{ __('capell-deployments::plugins.deployment_connection.cancel_publish') }}
                                                        </button>
                                                    @else
                                                        <span
                                                            class="text-gray-400"
                                                        >
                                                            {{ __('capell-deployments::plugins.deployment_connection.no_action') }}
                                                        </span>
                                                    @endif
                                                </td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        @endforeach

        @if (count($this->getConnections()) === 0)
            <p class="text-sm text-gray-500">
                {{ __('capell-deployments::plugins.deployment_connection.none_connected') }}
            </p>
        @endif
    </div>
</x-filament-panels::page>
