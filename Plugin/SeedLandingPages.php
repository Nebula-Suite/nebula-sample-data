<?php

declare(strict_types=1);

namespace Nebula\SampleData\Plugin;

use Nebula\LandingPage\Api\V1\Data\LandingPageInterface;
use Nebula\LandingPage\Api\V1\Data\LandingPageInterfaceFactory;
use Nebula\LandingPage\Api\V1\LandingPageRepositoryInterface;
use Nebula\SampleData\Model\ContentSource;
use Nebula\SampleData\Model\ProfileMaterializer;
use Nebula\SampleData\Model\RefreshMode;
use Siteation\Seed\Model\Generator\CmsGenerator;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Creates the free landing pages from content/landing-pages. The engine has no landing page phase,
 * so this runs after its CMS phase. Pages match on url key and are tracked for teardown.
 */
class SeedLandingPages
{
    public const TYPE = 'landing_page';
    private const ALL_STORES = 0;

    public function __construct(
        private readonly ContentSource $content,
        private readonly LandingPageRepositoryInterface $repository,
        private readonly LandingPageInterfaceFactory $factory,
        private readonly EntityTracker $tracker,
        private readonly RefreshMode $refreshMode
    ) {
    }

    /**
     * @param CmsGenerator $subject
     * @param mixed $result
     * @param RunContext $context
     * @param OutputInterface $output
     * @return mixed
     */
    public function afterGenerate(CmsGenerator $subject, mixed $result, RunContext $context, OutputInterface $output): mixed
    {
        $profile = $context->profile->getCode();
        if ($profile !== ProfileMaterializer::PROFILE || $this->refreshMode->isActive()) {
            return $result;
        }

        $created = 0;
        foreach ((array) $this->content->json('landing-pages/landing-pages.json')['pages'] as $definition) {
            $urlKey = (string) $definition['url_key'];
            if ($this->repository->getByUrlKey($urlKey, self::ALL_STORES) !== null) {
                continue;
            }

            /** @var LandingPageInterface $page */
            $page = $this->factory->create();
            $page->setTitle((string) $definition['title'])
                ->setUrlKey($urlKey)
                ->setIsActive((bool) $definition['is_active'])
                ->setContent($this->content->withPlainMedia($this->content->html('landing-pages/' . $definition['content_file'])))
                ->setLayout(LandingPageInterface::LAYOUT_DEFAULT)
                ->setDisplayMode(LandingPageInterface::DISPLAY_MODE_CONTENT)
                ->setRobots('INDEX,FOLLOW')
                ->setCanonicalMode(LandingPageInterface::CANONICAL_SELF)
                ->setMetaTitle((string) $definition['meta_title'])
                ->setMetaDescription((string) $definition['meta_description'])
                ->setStoreIds([self::ALL_STORES]);
            $saved = $this->repository->save($page);
            $this->tracker->record($context->runId, $profile, self::TYPE, (string) $saved->getPageId(), $urlKey);
            $created++;
        }
        $output->writeln(sprintf('  <info>Landing pages: %d created.</info>', $created));

        return $result;
    }
}
