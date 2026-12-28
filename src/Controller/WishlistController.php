<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Wishlist;
use App\Form\Type\Entity\DisplayConfigurationType;
use App\Form\Type\Entity\WishlistType;
use App\Repository\WishlistRepository;
use App\Repository\WishRepository;
use App\Service\CachedValuesGetter;
use Doctrine\Common\Collections\Order;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

class WishlistController extends AbstractController
{
    #[Route(path: '/wishlists', name: 'app_wishlist_index', methods: ['GET'])]
    #[Route(path: '/user/{username}/wishlists', name: 'app_shared_wishlist_index', methods: ['GET'])]
    public function index(WishlistRepository $wishlistRepository, CachedValuesGetter $cachedValuesGetter): Response
    {
        $this->denyAccessUnlessFeaturesEnabled(['wishlists']);

        $wishlists = $wishlistRepository->findBy(['parent' => null], ['name' => Order::Ascending->value]);

        $wishlistsCounter = \count($wishlists);
        $wishesCounter = 0;
        foreach ($wishlists as $wishlist) {
            $wishlistsCounter += $cachedValuesGetter->getCachedValues($wishlist)['counters']['children'] ?? 0;
            $wishesCounter += $cachedValuesGetter->getCachedValues($wishlist)['counters']['wishes'] ?? 0;
        }

        return $this->render('App/Wishlist/index.html.twig', [
            'wishlists' => $wishlists,
            'wishlistsCounter' => $wishlistsCounter,
            'wishesCounter' => $wishesCounter,
        ]);
    }

    #[Route(path: '/wishlists/edit', name: 'app_wishlist_edit_index', methods: ['GET', 'POST'])]
    public function editIndex(
        Request $request,
        TranslatorInterface $translator,
        ManagerRegistry $managerRegistry
    ): Response {
        $form = $this->createForm(DisplayConfigurationType::class, $this->getUser()->getWishlistsDisplayConfiguration());
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $managerRegistry->getManager()->flush();
            $this->addFlash('notice', $translator->trans('message.wishlist_index_edited'));

            return $this->redirectToRoute('app_wishlist_index');
        }

        return $this->render('App/Wishlist/edit_index.html.twig', [
            'form' => $form
        ]);
    }

    #[Route(path: '/wishlists/add', name: 'app_wishlist_add', methods: ['GET', 'POST'])]
    public function add(Request $request, WishlistRepository $wishlistRepository, TranslatorInterface $translator, ManagerRegistry $managerRegistry): Response
    {
        $this->denyAccessUnlessFeaturesEnabled(['wishlists']);

        $wishlist = new Wishlist();
        if ($request->query->has('parent')) {
            $parent = $wishlistRepository->findOneBy([
                'id' => $request->query->get('parent'),
                'owner' => $this->getUser(),
            ]);

            if ($parent === null) {
                throw $this->createNotFoundException();
            }

            $wishlist
                ->setParent($parent)
                ->setVisibility($parent->getVisibility())
            ;
        }

        $form = $this->createForm(WishlistType::class, $wishlist);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $managerRegistry->getManager()->persist($wishlist);
            $managerRegistry->getManager()->flush();

            $this->addFlash('notice', $translator->trans('message.wishlist_added', ['wishlist' => $wishlist->getName()]));

            return $this->redirectToRoute('app_wishlist_show', ['id' => $wishlist->getId()]);
        }

        return $this->render('App/Wishlist/add.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route(path: '/wishlists/{id}', name: 'app_wishlist_show', methods: ['GET'])]
    #[Route(path: '/user/{username}/wishlists/{id}', name: 'app_shared_wishlist_show', methods: ['GET'])]
    public function show(Wishlist $wishlist, WishlistRepository $wishlistRepository, WishRepository $wishRepository): Response
    {
        $this->denyAccessUnlessFeaturesEnabled(['wishlists']);

        return $this->render('App/Wishlist/show.html.twig', [
            'wishlist' => $wishlist,
            'children' => $wishlistRepository->findBy(['parent' => $wishlist]),
            'wishes' => $wishRepository->findBy(['wishlist' => $wishlist], ['position' => Order::Ascending->value, 'name' => Order::Ascending->value]),
        ]);
    }

    #[Route(path: '/wishlists/{id}/sort-wishes', name: 'app_wishlist_sort_wishes', methods: ['POST'])]
    public function sortWishes(Request $request, Wishlist $wishlist, WishRepository $wishRepository, ManagerRegistry $managerRegistry): Response
    {
        $this->denyAccessUnlessFeaturesEnabled(['wishlists']);

        $wishes = [];
        foreach ($wishRepository->findBy(['wishlist' => $wishlist]) as $wish) {
            $wishes[$wish->getId()] = $wish;
        }

        $position = 1;
        foreach ($request->request->all('wishes') as $id) {
            if (isset($wishes[$id])) {
                $wishes[$id]->setPosition($position++);
            }
        }

        $managerRegistry->getManager()->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route(path: '/wishlists/{id}/edit', name: 'app_wishlist_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Wishlist $wishlist, TranslatorInterface $translator, ManagerRegistry $managerRegistry): Response
    {
        $this->denyAccessUnlessFeaturesEnabled(['wishlists']);

        $form = $this->createForm(WishlistType::class, $wishlist);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $managerRegistry->getManager()->flush();
            $this->addFlash('notice', $translator->trans('message.wishlist_edited', ['wishlist' => $wishlist->getName()]));

            return $this->redirectToRoute('app_wishlist_show', ['id' => $wishlist->getId()]);
        }

        return $this->render('App/Wishlist/edit.html.twig', [
            'form' => $form,
            'wishlist' => $wishlist,
        ]);
    }

    #[Route(path: '/wishlists/{id}/delete', name: 'app_wishlist_delete', methods: ['POST'])]
    public function delete(Request $request, Wishlist $wishlist, TranslatorInterface $translator, ManagerRegistry $managerRegistry): Response
    {
        $this->denyAccessUnlessFeaturesEnabled(['wishlists']);

        $form = $this->createDeleteForm('app_wish_delete', $wishlist);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $managerRegistry->getManager()->remove($wishlist);
            $managerRegistry->getManager()->flush();
            $this->addFlash('notice', $translator->trans('message.wishlist_deleted', ['wishlist' => $wishlist->getName()]));
        }

        return $this->redirectToRoute('app_wishlist_index');
    }
}
