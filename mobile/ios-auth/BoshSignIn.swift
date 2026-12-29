// BEGIN BOSH SIGN IN
import AuthenticationServices
import UIKit

final class BoshBridgeViewController: CAPBridgeViewController {
    override func capacitorDidLoad() {
        super.capacitorDidLoad()
        bridge?.registerPluginInstance(BoshSignInPlugin())
        bridge?.registerPluginInstance(BoshConnectorActivityPlugin())
        bridge?.registerPluginInstance(BoshIOSOperatorLauncherPlugin())
    }
}

@objc(BoshSignInPlugin)
final class BoshSignInPlugin: CAPPlugin, CAPBridgedPlugin,
    ASWebAuthenticationPresentationContextProviding, ASAuthorizationControllerDelegate,
    ASAuthorizationControllerPresentationContextProviding {

    let identifier = "BoshSignInPlugin"
    let jsName = "BoshSignIn"
    let pluginMethods: [CAPPluginMethod] = [
        CAPPluginMethod(name: "open", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "signInWithApple", returnType: CAPPluginReturnPromise)
    ]
    private var appleAuthorization: ASAuthorizationController?
    private var appleCall: CAPPluginCall?
    private var session: ASWebAuthenticationSession?
    private let callbackScheme = "kg.bosh.tesla.auth"

    @objc func open(_ call: CAPPluginCall) {
        guard let token = call.getString("token"),
              token.range(of: "^[a-f0-9]{64}$", options: .regularExpression) != nil,
              call.getString("provider") == "google",
              let url = URL(string: "https://tesla.bosh.kg/drive-confirm#ios:google:" + token) else {
            call.reject("Invalid sign-in request")
            return
        }

        DispatchQueue.main.async {
            guard self.session == nil, self.appleCall == nil, self.bridge?.viewController?.view.window != nil else {
                call.reject("Sign-in window unavailable")
                return
            }
            let session = ASWebAuthenticationSession(url: url, callbackURLScheme: self.callbackScheme) { callback, error in
                DispatchQueue.main.async {
                    self.session = nil
                    if (error as? ASWebAuthenticationSessionError)?.code == .canceledLogin {
                        call.resolve(["cancelled": true])
                    } else if callback?.absoluteString == self.callbackScheme + "://complete" {
                        call.resolve(["cancelled": false])
                    } else {
                        call.reject("Sign-in did not complete")
                    }
                }
            }
            session.presentationContextProvider = self
            session.prefersEphemeralWebBrowserSession = true
            self.session = session
            if !session.start() {
                self.session = nil
                call.reject("Could not open sign-in window")
            }
        }
    }

    @objc func signInWithApple(_ call: CAPPluginCall) {
        guard let nonce = call.getString("nonce"),
              nonce.range(of: "^[a-f0-9]{64}$", options: .regularExpression) != nil else {
            call.reject("Invalid Apple sign-in request")
            return
        }

        DispatchQueue.main.async {
            guard self.appleCall == nil, self.session == nil,
                  self.bridge?.viewController?.view.window != nil else {
                call.reject("Sign-in window unavailable")
                return
            }
            let request = ASAuthorizationAppleIDProvider().createRequest()
            request.requestedScopes = [.email]
            request.nonce = nonce
            let controller = ASAuthorizationController(authorizationRequests: [request])
            controller.delegate = self
            controller.presentationContextProvider = self
            self.appleCall = call
            self.appleAuthorization = controller
            controller.performRequests()
        }
    }

    func presentationAnchor(for controller: ASAuthorizationController) -> ASPresentationAnchor {
        bridge?.viewController?.view.window ?? ASPresentationAnchor(frame: .zero)
    }

    func authorizationController(controller: ASAuthorizationController, didCompleteWithAuthorization authorization: ASAuthorization) {
        let call = appleCall
        appleCall = nil
        appleAuthorization = nil
        guard let credential = authorization.credential as? ASAuthorizationAppleIDCredential,
              let data = credential.authorizationCode, let code = String(data: data, encoding: .utf8) else {
            call?.reject("Apple authorization code unavailable")
            return
        }
        call?.resolve(["code": code])
    }

    func authorizationController(controller: ASAuthorizationController, didCompleteWithError error: Error) {
        let call = appleCall
        appleCall = nil
        appleAuthorization = nil
        if (error as? ASAuthorizationError)?.code == .canceled {
            call?.resolve(["cancelled": true])
        } else {
            call?.reject("Apple authorization failed")
        }
    }

    func presentationAnchor(for session: ASWebAuthenticationSession) -> ASPresentationAnchor {
        bridge?.viewController?.view.window ?? ASPresentationAnchor(frame: .zero)
    }
}
@objc(BoshIOSOperatorLauncherPlugin)
final class BoshIOSOperatorLauncherPlugin: CAPPlugin, CAPBridgedPlugin {
    let identifier = "BoshIOSOperatorLauncherPlugin"
    let jsName = "BoshIOSOperatorLauncher"
    let pluginMethods: [CAPPluginMethod] = [
        CAPPluginMethod(name: "open", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "notificationSettings", returnType: CAPPluginReturnPromise)
    ]

    @objc func notificationSettings(_ call: CAPPluginCall) {
        DispatchQueue.main.async {
            var path = UIApplication.openSettingsURLString
            if #available(iOS 16.0, *) { path = UIApplication.openNotificationSettingsURLString }
            guard let url = URL(string: path) else { call.reject("Settings unavailable"); return }
            UIApplication.shared.open(url, options: [:]) { opened in
                if opened { call.resolve() } else { call.reject("Settings unavailable") }
            }
        }
    }

    @objc func open(_ call: CAPPluginCall) {
        guard let scheme = call.getString("scheme"),
              ["spark://", "evion://", "tazatok://", "https://users.weway.tech/", "https://pay.namba.kg/"].contains(scheme),
              let url = URL(string: scheme) else {
            call.reject("Unknown operator application")
            return
        }
        DispatchQueue.main.async {
            // Do not open a payment/API website in Safari if the Universal Link fails.
            let options: [UIApplication.OpenExternalURLOptionsKey: Any] =
                url.scheme == "https" ? [.universalLinksOnly: true] : [:]
            UIApplication.shared.open(url, options: options) { opened in
                call.resolve(["opened": opened])
            }
        }
    }
}
// END BOSH SIGN IN
