<?php

declare(strict_types=1);

namespace EZSLab\Controller;

use EZSLab\Service\SourcingConfigRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Édition de la configuration de sourcing R1I (whitelist/blacklist, requêtes,
 * ranking, corpus) : persistance versionnée en BDD, activation explicite.
 * Rien n'est codé en dur côté runtime.
 */
final class SourcingConfigController extends AbstractController
{
    #[Route('/sourcing-config', name: 'sourcing_config_index', methods: ['GET'])]
    public function index(SourcingConfigRegistry $registry): Response
    {
        $registry->initialize();

        return $this->render('sourcing_config/index.html.twig', [
            'active' => $registry->active(),
            'history' => $registry->history(),
        ]);
    }

    #[Route('/sourcing-config', name: 'sourcing_config_save', methods: ['POST'])]
    public function save(Request $request, SourcingConfigRegistry $registry): Response
    {
        if ($request->headers->get('X-EZS-Sourcing-Config') !== 'save'
            || ($request->headers->has('Origin') && $request->headers->get('Origin') !== $request->getSchemeAndHttpHost())
            || ($request->headers->has('Sec-Fetch-Site') && $request->headers->get('Sec-Fetch-Site') !== 'same-origin')) {
            return new JsonResponse(['error' => 'Requête non autorisée.'], 403);
        }
        try {
            $action = $request->request->getString('action');
            if ($action === 'create') {
                $id = $registry->create($request->request->getString('json'), $request->request->getString('note'));
            } elseif ($action === 'create_lists') {
                $id = $registry->createFromLists(
                    $request->request->getString('base_json'),
                    $this->sourceRows($request, 'wl'),
                    $this->sourceRows($request, 'bl'),
                    $request->request->getString('note')
                );
            } elseif ($action === 'activate') {
                $id = filter_var($request->request->getString('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false) {
                    throw new \InvalidArgumentException();
                }
                $registry->activate($id);
            } else {
                throw new \InvalidArgumentException();
            }
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 422, ['Cache-Control' => 'no-store']);
        }

        return new JsonResponse(['id' => $id], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * Construit les entrées whitelist/blacklist depuis les tableaux éditables du formulaire
     * (champs wl_domain[]/wl_match[]/… et bl_domain[]/…). Les lignes sans domaine sont ignorées.
     *
     * @return list<array<string,mixed>>
     */
    private function sourceRows(Request $request, string $prefix): array
    {
        $domains = $request->request->all($prefix . '_domain');
        $matches = $request->request->all($prefix . '_match');
        $items = $request->request->all($prefix . '_items');
        $rows = [];
        $isBlacklist = $prefix === 'bl';
        $modes = $request->request->all($prefix . '_mode');
        $penalties = $request->request->all($prefix . '_penalty');
        $bonuses = $request->request->all($prefix . '_bonus');
        foreach ($domains as $i => $domain) {
            $domain = trim((string) $domain);
            if ($domain === '') {
                continue;
            }
            $row = [
                'domain' => $domain,
                'match' => in_array($matches[$i] ?? 'exact', ['exact', 'subdomains'], true) ? $matches[$i] : 'exact',
                'items' => $this->parseItems((string) ($items[$i] ?? '*')),
            ];
            if ($isBlacklist) {
                $mode = in_array($modes[$i] ?? 'exclude', ['exclude', 'penalize'], true) ? $modes[$i] : 'exclude';
                $row['mode'] = $mode;
                if ($mode === 'penalize') {
                    $row['penalty'] = is_numeric($penalties[$i] ?? null) ? $penalties[$i] + 0 : 0;
                }
            } else {
                $row['bonus'] = is_numeric($bonuses[$i] ?? null) ? $bonuses[$i] + 0 : 0;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return string|list<string> */
    private function parseItems(string $raw): string|array
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === '*') {
            return '*';
        }
        $list = array_values(array_filter(array_map('trim', explode(',', $raw)), fn (string $v) => $v !== ''));

        return $list === [] ? '*' : $list;
    }
}
