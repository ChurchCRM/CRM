<?php

namespace ChurchCRM\Authentication;

use ChurchCRM\Authentication\Requests\LocalUsernamePasswordRequest;
use ChurchCRM\Authentication\WebAuthn\StaffPasskeySite;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\PhpRenderer;

/**
 * The staff sign-in page, served by the session MVC. Members sign in at
 * `/portal/login`.
 */
final class StaffSignInPage
{
    public static function handle(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $pageArgs = self::pageArgs($request);

        if ($request->getMethod() === 'POST') {
            // A malformed form post can omit either field, and the request is strictly typed.
            $loginRequestBody = $request->getParsedBody() ?? [];

            $userPassRequest = new LocalUsernamePasswordRequest(
                (string) ($loginRequestBody['User'] ?? ''),
                (string) ($loginRequestBody['Password'] ?? '')
            );
            // Redirects and exits on success and on the two-factor step.
            $authenticationResult = AuthenticationManager::authenticate($userPassRequest);
            $pageArgs['sErrorText'] = $authenticationResult->message;
        }

        return self::render($response, $pageArgs);
    }

    /**
     * @param array<string, mixed> $pageArgs
     */
    public static function render(ResponseInterface $response, array $pageArgs): ResponseInterface
    {
        $renderer = new PhpRenderer(SystemURLs::getDocumentRoot() . '/session/templates/');

        return $renderer->render($response, 'begin-session.php', $pageArgs);
    }

    /**
     * @return array<string, mixed>
     */
    public static function pageArgs(ServerRequestInterface $request, ?string $error = null): array
    {
        $rawUserName = $request->getQueryParams()['username'] ?? '';
        $args = [
            'sRootPath'            => SystemURLs::getRootPath(),
            'localAuthNextStepURL' => AuthenticationManager::getStaffSignInURL(),
            'forgotPasswordURL'    => AuthenticationManager::getForgotPasswordURL(),
            'prefilledUserName'    => InputUtils::sanitizeText(is_string($rawUserName) ? $rawUserName : ''),
            'staffPasskeys'        => StaffPasskeySite::isAvailable($request),
            'staffPasskeyAutofill' => $error === null && !isset($request->getQueryParams()['manual']),
        ];
        if ($error !== null) {
            $args['sErrorText'] = $error;
        }

        return $args;
    }
}
