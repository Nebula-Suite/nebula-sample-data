<?php

declare(strict_types=1);

namespace Nebula\SampleData\Service;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Nebula\SampleData\Model\LegacyRename;
use Nebula\SampleData\Model\ProfileMaterializer;
use Siteation\Seed\Model\Cleaner;
use Siteation\Seed\Model\Generator\GeneratorPool;
use Siteation\Seed\Model\Profile\ProfileLoader;
use Siteation\Seed\Model\Profile\ProfileValidator;
use Siteation\Seed\Model\Run\CacheCleaner;
use Siteation\Seed\Model\Run\ProfileLock;
use Siteation\Seed\Model\Run\Reindexer;
use Siteation\Seed\Model\Run\RunContextFactory;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Applies and removes the nebula-sample profile by calling the engine's services directly, so it
 * works from a data patch as well as from the console. Unlike seed:generate it has no production
 * mode refusal (installing the sample is the merchant's explicit choice) and it runs the reindex,
 * cache clean and statistics refresh itself.
 */
class SampleInstaller
{
    public const SKIP_ENV = 'NEBULA_SAMPLE_SKIP';
    public const SKIP_CONFIG = 'nebula_sample/general/skip';

    public function __construct(
        private readonly ProfileLoader $profileLoader,
        private readonly ProfileValidator $profileValidator,
        private readonly RunContextFactory $runContextFactory,
        private readonly GeneratorPool $generatorPool,
        private readonly Cleaner $cleaner,
        private readonly ProfileLock $profileLock,
        private readonly Reindexer $reindexer,
        private readonly CacheCleaner $cacheCleaner,
        private readonly ProfileMaterializer $materializer,
        private readonly StatisticsRefresher $statistics,
        private readonly LegacyRename $legacyRename,
        private readonly State $appState,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * Whether the environment or the configuration asks to leave the sample out.
     *
     * @return bool
     */
    public function isSkipped(): bool
    {
        $env = getenv(self::SKIP_ENV);
        if ($env !== false && $env !== '' && $env !== '0') {
            return true;
        }

        return (bool) $this->scopeConfig->getValue(self::SKIP_CONFIG);
    }

    /**
     * @param OutputInterface $output
     * @return void
     * @throws LocalizedException when the profile is invalid
     */
    public function install(OutputInterface $output): void
    {
        $this->setArea();
        $profile = $this->profileLoader->load(ProfileMaterializer::PROFILE);
        $errors = $this->profileValidator->validate($profile);
        if ($errors !== []) {
            throw new LocalizedException(__('Sample profile is invalid: %1', implode('; ', $errors)));
        }

        $this->profileLock->run(ProfileMaterializer::PROFILE, function () use ($profile, $output): int {
            $output->writeln('Phase: <comment>rename</comment>');
            $this->legacyRename->apply($output);
            $context = $this->runContextFactory->create($profile, (int) ($profile->getSeed() ?? 1), null);
            foreach ($this->generatorPool->getGenerators() as $generator) {
                $output->writeln('Phase: <comment>' . $generator->label() . '</comment>');
                $generator->generate($context, $output);
            }

            return 0;
        });

        $output->writeln('Phase: <comment>reindex</comment>');
        $this->reindexer->reindex($output);
        $this->cacheCleaner->clean($output);
        $output->writeln(sprintf('Phase: <comment>statistics</comment> (%d aggregates)', $this->statistics->refresh()));
    }

    /**
     * @param OutputInterface $output
     * @return void
     */
    public function remove(OutputInterface $output): void
    {
        $this->setArea();
        $this->profileLock->run(ProfileMaterializer::PROFILE, function () use ($output): int {
            $this->cleaner->clean(ProfileMaterializer::PROFILE, null, $output);

            return 0;
        });
        $this->materializer->removeFiles();
        $this->reindexer->reindex($output);
        $this->cacheCleaner->clean($output);
        $this->statistics->refresh();
    }

    private function setArea(): void
    {
        try {
            $this->appState->setAreaCode(Area::AREA_CRONTAB);
        } catch (LocalizedException) {
            return;
        }
    }
}
