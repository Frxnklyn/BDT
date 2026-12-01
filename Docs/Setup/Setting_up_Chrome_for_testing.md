# Setting up Chrome browser for automated UI tests

In order to be able to control the version of Chrome you are testing with explicitly and to be able to test multiple versions, it is recommended to use one or more portable Chromes.

## Install a portable version of Chrome

1. Install [Chrome portable](https://portableapps.com/apps/internet/google_chrome_portable) somewhere
   accessible to the account running the tests (web server or scheduled task).
   The shipped path assumes `<INSTALLATION_ROOT>\data\axenox\BDT\GoogleChromePortable`.
2. For direct `vendor\bin\behat` runs, keep a separate profile directory:
   `<INSTALLATION_ROOT>\data\axenox\BDT\ChromeUserData`. This is the `browser.config.user_data_dir`
   default in [Behat/BaseConfig.yml](../../Behat/BaseConfig.yml), with debugging port `9222`.
   It keeps test-browser data separate from a normal Chrome profile. Direct Behat runs also use the
   browser manager; they do not require a manually launched Chrome.

**Do not launch local Chrome manually before RunTest or RunParallel.** BDT launches it itself.
Those actions replace the direct-Behat profile/port defaults with isolated profiles under
`data\axenox\BDT\chrome_profiles` and dynamically allocated ports.

## Configure BDT to launch Chrome

By default BDT starts Chrome itself. Browsers are configured by name in the app-config key
`BROWSER.DEFINITIONS`. Each entry is configured like the metamodel connector: `manager` selects the
browser type and `config` holds the settings of that type. The name itself never implies the type.
`BROWSER.DEFAULT` names the entry used when a run does not choose one with `--browser`. To configure a
new installation or migrate legacy settings, put both keys into
`<INSTALLATION_ROOT>\config\axenox.BDT.config.json`:

```json
{
  "BROWSER.DEFAULT": "local-chrome",
  "BROWSER.DEFINITIONS": {
    "local-chrome": {
      "manager": "\\axenox\\BDT\\Behat\\BrowserManagers\\LocalChromeManager",
      "config": {
        "executable": "data\\axenox\\BDT\\GoogleChromePortable\\App\\Chrome-bin\\chrome.exe",
        "headless": true,
        "port_band_interactive": "9201-9251",
        "port_band_scheduled": "9252-9300"
      }
    }
  }
}
```

- Names may contain lower-case letters, digits, `_` and `-` and must start with a letter or digit.
- `executable` must be the real `chrome.exe`, **not** `GoogleChromePortable.exe`: its single-instance
  lock breaks concurrent runs.
- The shipped config sets `headless` to `true`. If a definition omits it, Chrome runs
  headless unless a PHP debugger is attached. Set it to `false` to watch the browser.
- The port bands are the debugging-port windows for interactive runs (`RunTest`) and scheduled
  parallel runs (`RunParallel`). Keep them disjoint. A project's `bdt_parallel.yml` beside the base
  Behat config can override them with `port_band_interactive` and `port_band`, respectively.
  Range endpoints are inclusive: the shipped bands `9201-9251` and `9251-9300` overlap at `9251`;
  the installation example above deliberately starts the scheduled band at `9252`.
- Relative executable paths are resolved from the installation working directory used for Behat.
- **`BROWSER.DEFINITIONS` is replaced as a whole by a higher configuration layer, not merged entry by
  entry.** An installation that sets it must list every browser it uses, including the local one the
  package ships. The same applies to the `config` of an entry: include all settings the manager needs.
- Only the selected entry is read and validated. An entry nobody selects cannot break a run.
- A setting the selected browser type does not understand (for example a port band on a remote
  browser) makes the run fail with `No setter method found for UXON property "..."`.
- A `BROWSER.DEFAULT` that names no entry, an entry without `manager` or a `manager` that is not a browser
  manager class stops every run with an error naming the key to fix.

## Remote browser

A remote manager attaches to an externally started Chrome; it does not launch or stop that process.
Add it as a further entry next to the local one and select it per run with `--browser`. Use RunTest,
not RunParallel:

```json
{
  "BROWSER.DEFAULT": "local-chrome",
  "BROWSER.DEFINITIONS": {
    "local-chrome": {
      "manager": "\\axenox\\BDT\\Behat\\BrowserManagers\\LocalChromeManager",
      "config": {
        "executable": "data\\axenox\\BDT\\GoogleChromePortable\\App\\Chrome-bin\\chrome.exe",
        "headless": true,
        "port_band_interactive": "9201-9251",
        "port_band_scheduled": "9252-9300"
      }
    },
    "azure-chrome": {
      "manager": "\\axenox\\BDT\\Behat\\BrowserManagers\\RemoteChromeManager",
      "config": {
        "endpoint": "http://bdt-chrome.internal:9222",
        "base_url": "http://app-under-test.internal/"
      }
    }
  }
}
```

```console
vendor\bin\action axenox.BDT:RunTest --tags=@Status::Ready --browser=azure-chrome
```

Set `BROWSER.DEFAULT` to `azure-chrome` instead if every run should use the remote browser.

Both `endpoint` and `base_url` are required. `endpoint` is the Chrome DevTools HTTP(S) address
reachable from the test server. `base_url` is the workbench address **as seen by the remote browser**:
it is used for application navigation and becomes Mink's `base_url`. A container's `localhost`
usually refers to the container, not the application server, so the test server's own URL is not
necessarily usable. The manager normalizes the addresses and adds a trailing slash to `base_url`.
Credentials, query strings and fragments are not accepted in these URLs.

There is no command-line way to describe a browser: a remote browser is always a definition, selected
with `--browser` or made the default with `BROWSER.DEFAULT`. On a server, ship the definition through the
deployer's `default_app_config` for `axenox.BDT` so it ends up in the installation's
`config\axenox.BDT.config.json`. A different Chrome executable for a local browser likewise goes into
the `executable` setting of its definition (or a second local definition).

For deployment examples, see
[Run Chrome in a local Podman container](Running_Chrome_in_a_local_Podman_container.md) and
[Run Chrome in Azure Container Apps](Running_Chrome_in_Azure_Container_Apps.md).

## Legacy settings and precedence

The old keys are `BROWSER.MANAGER`, `BROWSER.MANAGER_CONFIG`, `PARALLEL.CHROME_PATH`,
`PARALLEL.CHROME_HEADLESS`, `PARALLEL.PORT_BAND_INTERACTIVE`, `PARALLEL.PORT_BAND_SCHEDULED`,
`REMOTE.CHROME_ENDPOINT` and `REMOTE.BASE_URL`. They remain readable for migration but should not be
used for a new installation. They know only one browser, so `--browser` is refused while they are in use.

The following table assumes no user-level overrides:

| What the installation config contains | Which settings BDT uses | `DEPRECATED: BDT browser` warning? |
|---|---|---|
| `BROWSER.DEFAULT` or `BROWSER.DEFINITIONS`, with or without legacy keys | The named definition; legacy keys are ignored. | No |
| Neither the new keys nor legacy keys | The shipped definitions (`local-chrome`). | No |
| Legacy local keys, no `BROWSER.MANAGER`, no non-empty legacy remote endpoint | Local manager; legacy local values override the shipped `local-chrome` settings. | Yes |
| A non-empty `REMOTE.CHROME_ENDPOINT`, no `BROWSER.MANAGER` | Remote manager with legacy `REMOTE.CHROME_ENDPOINT` and `REMOTE.BASE_URL`; no local defaults are imported. Both remote values are required. | Yes |
| A non-empty `BROWSER.MANAGER`, with or without other legacy keys | The selected manager and `BROWSER.MANAGER_CONFIG` (the shipped `local-chrome` settings if it is not set); other legacy keys are ignored. | Yes |
| A blank `BROWSER.MANAGER` and any other legacy keys | Legacy selection: non-empty remote endpoint selects remote; otherwise local. | Yes |
| Only `BROWSER.MANAGER_CONFIG` or a blank `BROWSER.MANAGER` | Local manager with `BROWSER.MANAGER_CONFIG` (the shipped `local-chrome` settings if it is not set). | Yes |

User-level settings also participate: BDT checks both installation and user layers for the new keys
and for legacy keys. The new keys in either layer disable the legacy path. When the legacy path is
active, only legacy keys actually present in those layers are used and named in the warning.

To migrate, move the values into an entry of `BROWSER.DEFINITIONS` (`manager` plus `config`), set
`BROWSER.DEFAULT` to its name and remove the legacy keys; check user configuration too. The old
`chrome:` extension node in a hand-written Behat config is also deprecated; use `browser:` as in
[Behat/BaseConfig.yml](../../Behat/BaseConfig.yml).

## Linux status and open questions

Linux process handling exists (process groups and `/proc`), but has not yet been verified on a Linux
host. The process host warns that wrapper scripts such as `google-chrome` can have a different name
from the real Chrome process, preventing process enumeration; point `executable` at the real binary.
Do not treat Windows validation or parser unit tests as Linux host validation.

The code does not pin a supported Chrome version or identify a validated Linux host/browser
combination. These remain open installation decisions; see the
[installation open questions](../index.md#open-questions-for-installation-operators).