<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Form\Type\Model\ProfileType;
use App\Security\LoginConfiguration;
use App\Security\OidcUserProvider;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Util\TargetPathTrait;
use Symfony\Contracts\Translation\TranslatorInterface;

class ProfileController extends AbstractController
{
    use TargetPathTrait;

    #[Route(path: '/profile', name: 'app_profile_index', methods: ['GET', 'POST'])]
    public function index(Request $request, TranslatorInterface $translator, ManagerRegistry $managerRegistry): Response
    {
        $user = $this->getUser();
        $form = $this->createForm(ProfileType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $managerRegistry->getManager()->flush();
            $this->addFlash('notice', $translator->trans('message.profile_updated'));

            return $this->redirectToRoute('app_profile_index');
        }

        return $this->render('App/Profile/index.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route(path: '/profile/oidc/link', name: 'app_profile_oidc_link', methods: ['POST'])]
    public function linkOidc(Request $request, LoginConfiguration $loginConfiguration): Response
    {
        if (!$loginConfiguration->isOidcEnabled()) {
            throw $this->createNotFoundException();
        }

        $form = $this->createDeleteForm('app_profile_oidc_link');
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->redirectToRoute('app_profile_index');
        }

        /** @var User $user */
        $user = $this->getUser();
        $request->getSession()->set(OidcUserProvider::LINK_SESSION_KEY, $user->getId());
        $this->saveTargetPath($request->getSession(), 'main', $this->generateUrl('app_profile_index'));

        return $this->redirectToRoute('_oidc_login_start_main');
    }

    #[Route(path: '/profile/oidc/unlink', name: 'app_profile_oidc_unlink', methods: ['POST'])]
    public function unlinkOidc(Request $request, TranslatorInterface $translator, ManagerRegistry $managerRegistry, LoginConfiguration $loginConfiguration): Response
    {
        if (!$loginConfiguration->isOidcEnabled()) {
            throw $this->createNotFoundException();
        }

        $form = $this->createDeleteForm('app_profile_oidc_unlink');
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var User $user */
            $user = $this->getUser();
            $user->setOidcSub(null);
            $managerRegistry->getManager()->flush();
            $this->addFlash('notice', $translator->trans('message.oidc.unlinked'));
        }

        return $this->redirectToRoute('app_profile_index');
    }
}
