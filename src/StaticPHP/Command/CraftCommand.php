<?php

declare(strict_types=1);

namespace StaticPHP\Command;

use StaticPHP\DI\ApplicationContext;
use StaticPHP\Doctor\Doctor;
use StaticPHP\Exception\ValidationException;
use StaticPHP\Package\PackageBuilder;
use StaticPHP\Package\PackageInstaller;
use StaticPHP\Runtime\SystemTarget;
use StaticPHP\Util\FileSystem;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

#[AsCommand('craft', 'Build static-php from craft.yml')]
class CraftCommand extends BaseCommand
{
    public function configure(): void
    {
        $this->addArgument('craft', null, 'Path to craft.yml file', WORKING_DIR . '/craft.yml');
        $this->addOption('prepare-frankenphp-runtime', null, null, 'Record a fresh native runtime for subsequent FrankenPHP app builds');
        $this->addOption('reuse-frankenphp-runtime', null, null, 'Rebuild only FrankenPHP using a matching prepared native runtime');
    }

    public function handle(): int
    {
        $craft_file = $this->getArgument('craft');
        if (!file_exists($craft_file)) {
            $this->output->writeln('<error>craft.yml not found, please create one!</error>');
            return static::USER_ERROR;
        }

        $craft = $this->validateAndParseCraftFile($craft_file);

        // set verbosity
        $this->output->setVerbosity($craft['verbosity']);

        // sync logger level and ApplicationContext debug mode to match the new verbosity
        $level = match ($this->output->getVerbosity()) {
            OutputInterface::VERBOSITY_VERBOSE => 'info',
            OutputInterface::VERBOSITY_VERY_VERBOSE, OutputInterface::VERBOSITY_DEBUG => 'debug',
            default => 'warning',
        };
        logger()->setLevel($level);
        ApplicationContext::setDebug($this->output->getVerbosity() >= OutputInterface::VERBOSITY_DEBUG);

        // apply env
        array_walk($craft['extra-env'], fn ($v, $k) => f_putenv("{$k}={$v}"));

        $prepare = (bool) $this->getOption('prepare-frankenphp-runtime');
        $reuse = (bool) $this->getOption('reuse-frankenphp-runtime');
        if ($prepare || $reuse) {
            $embedType = getenv('SPC_CMD_VAR_PHP_EMBED_TYPE') ?: 'static';
            if ($prepare && $reuse || PHP_OS_FAMILY !== 'Linux' || SystemTarget::getTargetOS() !== 'Linux' || SystemTarget::isCrossCompiling()
                || $craft['sapi'] !== ['frankenphp'] || $embedType !== 'static' || empty($craft['build-options']['enable-zts'])
                || $craft['shared-extensions'] !== [] || !empty($craft['build-options']['build-shared'])
                || array_any(['all', 'cli', 'cgi', 'fpm', 'micro', 'embed'], fn ($sapi) => !empty($craft['build-options']["build-{$sapi}"]))
                || !empty($craft['build-options']['maintainer-skip-build']) || !empty($craft['build-options']['with-added-patch'])) {
                throw new ValidationException('Use one FrankenPHP runtime option with a native Linux, static, ZTS FrankenPHP-only craft configuration.');
            }
            if ($reuse && $craft['clean-build']) {
                throw new ValidationException('Set clean-build to false when reusing a prepared FrankenPHP runtime.');
            }
        }

        // run doctor
        if (!$reuse && $craft['craft-options']['doctor']) {
            f_putenv('SPC_DOCTOR_WITH_RUST=' . (int) $craft['doctor-options']['with-rust']);
            $doctor = new Doctor($this->output, FIX_POLICY_AUTOFIX);
            if ($doctor->checkAll()) {
                Doctor::markPassed();
                $this->output->writeln('');
            } else {
                $this->output->writeln('<error>Doctor check failed, please fix the issues and try again.</error>');
                return static::ENVIRONMENT_ERROR;
            }
        }

        // parse download-options to installer's dl options
        $build_options = $craft['build-options'];
        if (!$craft['craft-options']['download']) {
            $build_options['no-download'] = true;
        }
        foreach ($craft['download-options'] as $k => $v) {
            $build_options["dl-{$k}"] = $v;
        }

        // parse SAPI
        foreach ($craft['sapi'] as $name) {
            $build_options["build-{$name}"] = true;
        }

        // merge craft-level packages into with-packages option
        if ($craft['packages'] !== []) {
            $existing = parse_comma_list($build_options['with-packages'] ?? '');
            $build_options['with-packages'] = implode(',', array_unique(array_merge($existing, $craft['packages'])));
        }

        // merge shared-extensions into build-shared option
        if ($craft['shared-extensions'] !== []) {
            $existing = parse_extension_list($build_options['build-shared'] ?? '');
            $build_options['build-shared'] = implode(',', array_unique(array_merge($existing, $craft['shared-extensions'])));
        }

        // clean build
        if ($craft['clean-build']) {
            FileSystem::resetDir(BUILD_ROOT_PATH);
            FileSystem::resetDir(SOURCE_PATH);
        }

        if ($prepare) {
            foreach ([BUILD_LIB_PATH, BUILD_INCLUDE_PATH] as $path) {
                if (is_dir($path) && count(scandir($path) ?: []) > 2) {
                    throw new ValidationException('Preparing a FrankenPHP runtime requires empty library and include directories. Use a fresh buildroot or clean-build.');
                }
            }
            FileSystem::removeFileIfExists(BUILD_ROOT_PATH . '/.frankenphp-runtime.json');
        }
        if ($prepare || $reuse) {
            $build_options['prepare-frankenphp-runtime'] = $prepare;
            $build_options['reuse-frankenphp-runtime'] = $reuse;
        }

        $starttime = microtime(true);
        // run installer
        $installer = new PackageInstaller($build_options);
        ApplicationContext::get(PackageBuilder::class)->setArgument('extensions', implode(',', $craft['extensions']));
        $installer->addBuildPackage('php');
        $installer->run(true);

        $usedtime = round(microtime(true) - $starttime, 1);
        $this->output->writeln("\n━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━");
        $this->output->writeln("<info>✔ BUILD SUCCESSFUL ({$usedtime} s)</info>");
        $this->output->writeln("━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n");

        $installer->printBuildPackageOutputs();

        return static::SUCCESS;
    }

    /**
     * Validate and parse craft.yml file to array.
     *
     * @param string $craft_file craft.yml path
     * @return array{
     *     php-version: string,
     *     extensions: array<string>,
     *     shared-extensions: array<string>,
     *     packages: array<string>,
     *     sapi: array<string>,
     *     verbosity: 128|16|256|32|64|8,
     *     debug: bool,
     *     clean-build: bool,
     *     build-options: array<string, mixed>,
     *     download-options: array<string, mixed>,
     *     extra-env: array<string, string>,
     *     doctor-options: array{
     *         with-rust: bool
     *     },
     *     craft-options: array{
     *         doctor: bool,
     *         download: bool,
     *         build: bool
     *     }
     * }  Parsed craft content
     */
    private function validateAndParseCraftFile(string $craft_file): array
    {
        $build_options = $this->getApplication()->find('build:php')->getDefinition()->getOptions();
        $download_options = $this->getApplication()->find('download')->getDefinition()->getOptions();
        try {
            $craft = Yaml::parseFile($craft_file);
        } catch (ParseException $e) {
            throw new ValidationException("Craft file '{$craft_file}' is broken: {$e->getMessage()}");
        }
        if (!is_assoc_array($craft)) {
            throw new ValidationException("Craft file '{$craft_file}' must be an associative array.");
        }

        // check php-version
        if (isset($craft['php-version']) && !preg_match('/^(\d+)(\.\d+)?(\.\d+)?(?:(?:alpha|beta|RC)\d+)?$/', strval($craft['php-version']))) {
            throw new ValidationException("Craft file '{$craft_file}' has invalid 'php-version' field, it should be in format of '8.0.0' or '8.6.0RC1'.");
        }

        // check php extensions field
        if (!isset($craft['extensions'])) {
            throw new ValidationException("Craft file '{$craft_file}' must have 'extensions' field.");
        }
        // parse extension if not list
        if (is_string($craft['extensions'])) {
            $craft['extensions'] = parse_extension_list($craft['extensions']);
        }

        // check shared-extensions field
        if (!isset($craft['shared-extensions'])) {
            $craft['shared-extensions'] = [];
        } elseif (is_string($craft['shared-extensions'])) {
            $craft['shared-extensions'] = parse_extension_list($craft['shared-extensions']);
        }

        // check libs and additional packages
        $v2_libs = parse_comma_list($craft['libs'] ?? []);
        $v3_packages = parse_comma_list($craft['packages'] ?? []);
        $craft['packages'] = array_merge($v2_libs, $v3_packages);

        // check PHP SAPI
        if (!isset($craft['sapi'])) {
            throw new ValidationException('Craft file "sapi" is required.');
        }
        if (is_string($craft['sapi'])) {
            $craft['sapi'] = parse_comma_list($craft['sapi']);
        }

        // verbosity
        $debug = $craft['debug'] ?? false;
        $verbosity_level = $debug
            ? OutputInterface::VERBOSITY_DEBUG
            : match ((int) ($craft['verbosity'] ?? 0)) {
                OutputInterface::VERBOSITY_QUIET => OutputInterface::VERBOSITY_QUIET,
                OutputInterface::VERBOSITY_VERBOSE => OutputInterface::VERBOSITY_VERBOSE,
                OutputInterface::VERBOSITY_VERY_VERBOSE => OutputInterface::VERBOSITY_VERY_VERBOSE,
                OutputInterface::VERBOSITY_DEBUG => OutputInterface::VERBOSITY_DEBUG,
                default => OutputInterface::VERBOSITY_NORMAL,
            };
        $craft['verbosity'] = $verbosity_level;

        // clean-build (if true, reset before all builds)
        $craft['clean-build'] ??= false;

        // build-options
        if (isset($craft['build-options'])) {
            if (!is_assoc_array($craft['build-options'])) {
                throw new ValidationException('Craft file "build" options must be an associative array.');
            }
            foreach ($craft['build-options'] as $key => $value) {
                if (!isset($build_options[$key])) {
                    throw new ValidationException('Craft file "build" option "' . $key . '" is invalid.');
                }
                if ($build_options[$key]->isArray() && !is_array($value)) {
                    throw new ValidationException('Craft file "build" option "' . $key . '" must be an array.');
                }
            }
        } else {
            $craft['build-options'] = [];
        }

        // download-options
        if (isset($craft['download-options'])) {
            if (!is_assoc_array($craft['download-options'])) {
                throw new ValidationException('Craft file "download" options must be an associative array.');
            }
            foreach ($craft['download-options'] as $key => $value) {
                if (!isset($download_options[$key])) {
                    throw new ValidationException('Craft file "download" option "' . $key . '" is invalid.');
                }
                if ($download_options[$key]->isArray() && !is_array($value)) {
                    throw new ValidationException('Craft file "download" option "' . $key . '" must be an array.');
                }
            }
        } else {
            $craft['download-options'] = [];
        }

        // post-parse: parse php-version field to download options
        if (isset($craft['php-version'])) {
            $craft['download-options']['with-php'] = strval($craft['php-version']);
            $craft['download-options']['ignore-cache'] = (($craft['download-options']['ignore-cache'] ?? false) === true ? true : 'php-src');
        }

        // extra-env
        if (isset($craft['extra-env'])) {
            if (!is_assoc_array($craft['extra-env'])) {
                throw new ValidationException('Craft file "extra-env" must be an associative array.');
            }
        } else {
            $craft['extra-env'] = [];
        }

        // craft-options
        $craft['craft-options']['doctor'] ??= true;
        $craft['craft-options']['download'] ??= true;
        $craft['doctor-options']['with-rust'] ??= false;

        return $craft;
    }
}
