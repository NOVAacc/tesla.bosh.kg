import { mkdir, copyFile, readFile, writeFile } from 'node:fs/promises';
import xcode from 'xcode';
import plist from 'plist';

const targetName = 'ConnectorActivity';
const directory = 'ios/App';
const projectPath = directory + '/App.xcodeproj/project.pbxproj';
const sources = new URL('./ios-live-activity/', import.meta.url);

export async function configureIosLiveActivity() {
  const project = xcode.project(projectPath).parseSync();
  const { uuid: appId, firstTarget: app } = project.getFirstTarget();
  const { uuid: projectId, firstProject } = project.getFirstProject();
  const objects = project.hash.project.objects;
  const ref = (value, comment) => ({ value, comment });
  const quote = value => '"' + value + '"';
  const add = (section, name, properties) => {
    const id = project.generateUuid();
    const entries = objects[section] ??= {};
    entries[id] = { isa: section, ...properties };
    entries[id + '_comment'] = name;
    return id;
  };

  let target = Object.values(objects.PBXNativeTarget).find(entry => entry.name === targetName);
  if (!target) {
    const product = add('PBXFileReference', targetName + '.appex', {
      explicitFileType: 'wrapper.app-extension', includeInIndex: 0,
      path: targetName + '.appex', sourceTree: 'BUILT_PRODUCTS_DIR',
    });
    const references = ['ConnectorActivityAttributes.swift', 'ConnectorActivityWidget.swift', 'Info.plist'].map(name =>
      ref(add('PBXFileReference', name, {
        lastKnownFileType: name.endsWith('.swift') ? 'sourcecode.swift' : 'text.plist.xml',
        path: name, sourceTree: quote('<group>'),
      }), name));
    const group = add('PBXGroup', targetName, {
      children: references, path: targetName, sourceTree: quote('<group>'),
    });
    objects.PBXGroup[firstProject.mainGroup].children.push(ref(group, targetName));
    objects.PBXGroup[firstProject.productRefGroup].children.push(ref(product, targetName + '.appex'));

    const phase = (section, name, files, extra) => add(section, name, {
      buildActionMask: 2147483647, files, runOnlyForDeploymentPostprocessing: 0, ...extra,
    });
    const built = (file, label, settings) => {
      const name = file.comment + ' in ' + label;
      return ref(add('PBXBuildFile', name, {
        fileRef: file.value, fileRef_comment: file.comment, ...(settings ? { settings } : {}),
      }), name);
    };
    const phases = [
      ref(phase('PBXSourcesBuildPhase', 'Sources', references.slice(0, 2).map(file => built(file, 'Sources'))), 'Sources'),
      ref(phase('PBXFrameworksBuildPhase', 'Frameworks', []), 'Frameworks'),
      ref(phase('PBXResourcesBuildPhase', 'Resources', []), 'Resources'),
    ];
    const appSources = app.buildPhases.find(entry => objects.PBXSourcesBuildPhase[entry.value]);
    objects.PBXSourcesBuildPhase[appSources.value].files.push(built(references[0], 'Sources'));
    const configs = objects.XCConfigurationList[app.buildConfigurationList].buildConfigurations.map(refConfig => {
      const { name } = objects.XCBuildConfiguration[refConfig.value];
      return ref(add('XCBuildConfiguration', name, { name, buildSettings: {} }), name);
    });
    const configList = add('XCConfigurationList', 'Build configuration list for ' + targetName, {
      buildConfigurations: configs, defaultConfigurationIsVisible: 0, defaultConfigurationName: 'Release',
    });
    const extensionId = add('PBXNativeTarget', targetName, {
      name: targetName, productName: targetName, productType: quote('com.apple.product-type.app-extension'),
      productReference: product, productReference_comment: targetName + '.appex',
      buildConfigurationList: configList, buildPhases: phases, dependencies: [], buildRules: [],
    });
    target = objects.PBXNativeTarget[extensionId];
    firstProject.targets.push(ref(extensionId, targetName));
    const proxy = add('PBXContainerItemProxy', 'PBXContainerItemProxy', {
      containerPortal: projectId, proxyType: 1, remoteGlobalIDString: extensionId, remoteInfo: targetName,
    });
    const dependency = add('PBXTargetDependency', 'PBXTargetDependency', { target: extensionId, targetProxy: proxy });
    app.dependencies.push(ref(dependency, 'PBXTargetDependency'));
    const label = 'Embed App Extensions';
    const embed = phase('PBXCopyFilesBuildPhase', label, [
      built(ref(product, targetName + '.appex'), label, { ATTRIBUTES: ['RemoveHeadersOnCopy'] }),
    ], { name: quote(label), dstPath: quote(''), dstSubfolderSpec: 13 });
    app.buildPhases.push(ref(embed, label));
    if (firstProject.attributes?.TargetAttributes?.[appId]) {
      firstProject.attributes.TargetAttributes[extensionId] = { ProvisioningStyle: 'Automatic' };
    }
  }

  const appConfigs = objects.XCConfigurationList[app.buildConfigurationList].buildConfigurations;
  for (const config of objects.XCConfigurationList[target.buildConfigurationList].buildConfigurations) {
    const extension = objects.XCBuildConfiguration[config.value];
    const main = objects.XCBuildConfiguration[appConfigs.find(entry => entry.comment === extension.name).value].buildSettings;
    const bundle = main.PRODUCT_BUNDLE_IDENTIFIER.replace(/^"|"$/g, '');
    extension.buildSettings = {
      APPLICATION_EXTENSION_API_ONLY: 'YES', CODE_SIGN_STYLE: 'Automatic',
      CURRENT_PROJECT_VERSION: main.CURRENT_PROJECT_VERSION ?? 1,
      ...(main.DEVELOPMENT_TEAM ? { DEVELOPMENT_TEAM: main.DEVELOPMENT_TEAM } : {}),
      INFOPLIST_FILE: targetName + '/Info.plist', IPHONEOS_DEPLOYMENT_TARGET: '16.2',
      LD_RUNPATH_SEARCH_PATHS: [quote('$(inherited)'), quote('@executable_path/../../Frameworks')],
      MARKETING_VERSION: main.MARKETING_VERSION ?? '1.0',
      PRODUCT_BUNDLE_IDENTIFIER: bundle + '.ConnectorActivity',
      PRODUCT_NAME: quote('$(TARGET_NAME)'), SDKROOT: 'iphoneos', SKIP_INSTALL: 'YES',
      SWIFT_VERSION: '5.0', TARGETED_DEVICE_FAMILY: main.TARGETED_DEVICE_FAMILY ?? quote('1,2'),
    };
  }

  const targetDirectory = directory + '/' + targetName;
  await mkdir(targetDirectory, { recursive: true });
  await Promise.all(['ConnectorActivityAttributes.swift', 'ConnectorActivityWidget.swift'].map(name =>
    copyFile(new URL(name, sources), targetDirectory + '/' + name)));
  await writeFile(targetDirectory + '/Info.plist', plist.build({
    CFBundleDisplayName: 'Bosh Charge',
    CFBundleExecutable: '$(EXECUTABLE_NAME)',
    CFBundleIdentifier: '$(PRODUCT_BUNDLE_IDENTIFIER)',
    CFBundleName: '$(PRODUCT_NAME)',
    CFBundlePackageType: 'XPC!',
    CFBundleShortVersionString: '$(MARKETING_VERSION)',
    CFBundleVersion: '$(CURRENT_PROJECT_VERSION)',
    NSExtension: { NSExtensionPointIdentifier: 'com.apple.widgetkit-extension' },
  }));
  await writeFile(projectPath, project.writeSync());

  const infoPath = directory + '/App/Info.plist';
  const info = plist.parse(await readFile(infoPath, 'utf8'));
  info.NSSupportsLiveActivities = true;
  const schemes = info.CFBundleURLTypes ??= [];
  if (!schemes.some(entry => entry.CFBundleURLSchemes?.includes('kg.bosh.tesla.activity'))) {
    schemes.push({ CFBundleTypeRole: 'Viewer', CFBundleURLSchemes: ['kg.bosh.tesla.activity'] });
  }
  await writeFile(infoPath, plist.build(info));
}
